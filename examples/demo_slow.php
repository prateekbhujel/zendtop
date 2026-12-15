<?php

declare(strict_types=1);

/**
 * Realistic unoptimized PHP app: e-commerce order dashboard with:
 *  1) Classic N+1 SQLite/PDO query inside a foreach loop (1 + 120 customer queries + 120 item queries = 241 queries!)
 *  2) Wasteful per-row JSON re-encoding + string concatenation allocations
 */

final class OrderDatabase
{
    public static function bootstrap(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE customers (id INTEGER PRIMARY KEY, name TEXT, tier TEXT, country TEXT)');
        $pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, customer_id INTEGER, total_cents INTEGER, status TEXT)');
        $pdo->exec('CREATE TABLE order_items (id INTEGER PRIMARY KEY, order_id INTEGER, sku TEXT, qty INTEGER, price_cents INTEGER)');

        $pdo->beginTransaction();
        $cStmt = $pdo->prepare('INSERT INTO customers (id, name, tier, country) VALUES (?, ?, ?, ?)');
        for ($i = 1; $i <= 40; $i++) {
            $cStmt->execute([$i, "Customer #{$i}", 0 === $i % 5 ? 'enterprise' : 'pro', 0 === $i % 2 ? 'NP' : 'US']);
        }
        $oStmt = $pdo->prepare('INSERT INTO orders (id, customer_id, total_cents, status) VALUES (?, ?, ?, ?)');
        $iStmt = $pdo->prepare('INSERT INTO order_items (order_id, sku, qty, price_cents) VALUES (?, ?, ?, ?)');
        for ($o = 1; $o <= 300; $o++) {
            $cid = (($o - 1) % 40) + 1;
            $oStmt->execute([$o, $cid, 2500 + ($o * 137), 0 === $o % 4 ? 'pending' : 'paid']);
            for ($k = 1; $k <= 4; $k++) {
                $iStmt->execute([$o, sprintf('SKU-%03d-%d', $o, $k), $k, 800 + $k * 150]);
            }
        }
        $pdo->commit();

        return $pdo;
    }
}

final class CustomerRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function findById(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT id, name, tier, country FROM customers WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }
}

final class OrderItemRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function findForOrder(int $orderId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, sku, qty, price_cents FROM order_items WHERE order_id = ?');
        $stmt->execute([$orderId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

final class PriceCalculator
{
    public function computeOrderSummary(array $order, array $customer, array $items): array
    {
        $subtotal = 0;
        $labels = [];
        foreach ($items as $item) {
            $subtotal += $this->lineTotal((int) $item['qty'], (int) $item['price_cents']);
            $labels[] = $this->formatLineLabel($item);
        }

        $discount = 'enterprise' === ($customer['tier'] ?? '') ? (int) round($subtotal * 0.15) : 0;
        $tax = (int) round(($subtotal - $discount) * 0.13);

        return [
            'order_id' => (int) $order['id'],
            'customer' => $customer['name'] ?? 'Unknown',
            'tier' => $customer['tier'] ?? 'free',
            'subtotal' => $subtotal,
            'discount' => $discount,
            'tax' => $tax,
            'grand_total' => $subtotal - $discount + $tax,
            'lines' => $labels,
        ];
    }

    private function lineTotal(int $qty, int $priceCents): int
    {
        $total = 0;
        for ($i = 0; $i < $qty; $i++) {
            $total += $priceCents;
        }

        return $total;
    }

    private function formatLineLabel(array $item): string
    {
        $padding = str_repeat(' ', 64);
        $copy = json_decode(json_encode($item), true);

        return trim($padding).$copy['sku'].' x'.$copy['qty'];
    }
}

final class ReportSerializer
{
    public function renderDashboard(array $rows): string
    {
        $chunks = [];
        $audit = [];
        foreach ($rows as $row) {
            // Wasteful repeated encoding & redundant deep cloning
            $encoded = json_encode($row);
            $audit[] = str_repeat($encoded, 60);
            $chunks[] = $this->formatRow($row, $encoded);
        }

        return json_encode(['count' => \count($chunks), 'audit_bytes' => \strlen(implode('', $audit)), 'rows' => $chunks]);
    }

    private function formatRow(array $row, string $encoded): array
    {
        $decoded = json_decode($encoded, true);
        $decoded['checksum'] = hash('sha256', $encoded);

        return $decoded;
    }
}

final class OrderDashboardService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly CustomerRepository $customers,
        private readonly OrderItemRepository $items,
        private readonly PriceCalculator $calculator,
        private readonly ReportSerializer $serializer,
    ) {}

    public function build(): string
    {
        $orders = $this->pdo->query('SELECT id, customer_id, total_cents, status FROM orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);

        $rows = [];
        foreach ($orders as $order) {
            // N+1 #1: one customer query per order!
            $customer = $this->customers->findById((int) $order['customer_id']);
            // N+1 #2: one order_items query per order!
            $orderItems = $this->items->findForOrder((int) $order['id']);
            $rows[] = $this->calculator->computeOrderSummary($order, $customer, $orderItems);
        }

        return $this->serializer->renderDashboard($rows);
    }
}

$pdo = OrderDatabase::bootstrap();
$service = new OrderDashboardService(
    $pdo,
    new CustomerRepository($pdo),
    new OrderItemRepository($pdo),
    new PriceCalculator(),
    new ReportSerializer(),
);

$payload = $service->build();
echo sprintf("Rendered %d orders (%d bytes)\n", 300, \strlen($payload));
