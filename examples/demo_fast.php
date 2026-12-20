<?php

declare(strict_types=1);

// The same dashboard as demo_slow.php, with three reads and no audit buffer.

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
        $cRows = [];
        for ($i = 1; $i <= 40; $i++) {
            $cRows[] = sprintf("(%d, 'Customer #%d', '%s', '%s')", $i, $i, 0 === $i % 5 ? 'enterprise' : 'pro', 0 === $i % 2 ? 'NP' : 'US');
        }
        $pdo->exec('INSERT INTO customers (id, name, tier, country) VALUES '.implode(',', $cRows));

        $oRows = [];
        $iRows = [];
        for ($o = 1; $o <= 300; $o++) {
            $cid = (($o - 1) % 40) + 1;
            $oRows[] = sprintf("(%d, %d, %d, '%s')", $o, $cid, 2500 + ($o * 137), 0 === $o % 4 ? 'pending' : 'paid');
            for ($k = 1; $k <= 4; $k++) {
                $iRows[] = sprintf("(%d, 'SKU-%03d-%d', %d, %d)", $o, $o, $k, $k, 800 + $k * 150);
            }
        }
        $pdo->exec('INSERT INTO orders (id, customer_id, total_cents, status) VALUES '.implode(',', $oRows));
        $pdo->exec('INSERT INTO order_items (order_id, sku, qty, price_cents) VALUES '.implode(',', $iRows));
        $pdo->commit();

        return $pdo;
    }
}

final class CustomerRepository
{
    public function __construct(private readonly PDO $pdo) {}

    /** @param list<int> $ids */
    public function findByIds(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $placeholders = implode(',', array_fill(0, \count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT id, name, tier, country FROM customers WHERE id IN ({$placeholders})");
        $stmt->execute($ids);

        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['id']] = $row;
        }

        return $map;
    }
}

final class OrderItemRepository
{
    public function __construct(private readonly PDO $pdo) {}

    /** @param list<int> $orderIds */
    public function findForOrders(array $orderIds): array
    {
        $placeholders = implode(',', array_fill(0, \count($orderIds), '?'));
        $stmt = $this->pdo->prepare("SELECT id, order_id, sku, qty, price_cents FROM order_items WHERE order_id IN ({$placeholders})");
        $stmt->execute($orderIds);

        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $grouped[(int) $row['order_id']][] = $row;
        }

        return $grouped;
    }
}

final class PriceCalculator
{
    public function computeOrderSummary(array $order, array $customer, array $items): array
    {
        $subtotal = 0;
        $labels = [];
        foreach ($items as $item) {
            $subtotal += ((int) $item['qty']) * ((int) $item['price_cents']);
            $labels[] = $item['sku'].' x'.$item['qty'];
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
}

final class ReportSerializer
{
    public function renderDashboard(array $rows): string
    {
        $auditBytes = 0;
        foreach ($rows as $index => $row) {
            $encoded = json_encode($row);
            $auditBytes += 60 * \strlen($encoded);
            $rows[$index]['checksum'] = hash('sha256', $encoded);
        }

        return json_encode(['count' => \count($rows), 'audit_bytes' => $auditBytes, 'rows' => $rows]);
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
        $customerIds = array_map(static fn (array $o): int => (int) $o['customer_id'], $orders);
        $orderIds = array_map(static fn (array $o): int => (int) $o['id'], $orders);

        $customersById = $this->customers->findByIds($customerIds);
        $itemsByOrder = $this->items->findForOrders($orderIds);

        $rows = [];
        foreach ($orders as $order) {
            $oid = (int) $order['id'];
            $cid = (int) $order['customer_id'];
            $rows[] = $this->calculator->computeOrderSummary($order, $customersById[$cid] ?? [], $itemsByOrder[$oid] ?? []);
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
