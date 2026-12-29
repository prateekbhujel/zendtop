<?php

declare(strict_types=1);

namespace ZendTop\Profile;

/**
 * Orders discovered .ztp captures newest-first while preventing a bursty app
 * or high-PID worker from starving other apps or workers within the same second.
 */
final class CaptureOrdering
{
    /**
     * @template T of array{mtime: int, name: string, path: string, dirIdx: int}
     * @param list<T> $files
     * @return list<T>
     */
    public static function orderNewestFirst(array $files): array
    {
        if (\count($files) <= 1) {
            return $files;
        }

        /** @var array<int, array<string, list<array{file: T, streamSeq: ?int}>>> $byMtime */
        $byMtime = [];
        foreach ($files as $file) {
            $streamKey = $file['dirIdx']."\0";
            $streamSeq = null;
            if (1 === preg_match('/^\d+-(\d+(?:-[0-9a-f]+)?)-(\d+)\.ztp$/', $file['name'], $m)) {
                $streamKey .= $m[1];
                $streamSeq = (int) $m[2];
            }
            $byMtime[$file['mtime']][$streamKey][] = ['file' => $file, 'streamSeq' => $streamSeq];
        }

        krsort($byMtime, \SORT_NUMERIC);

        $ordered = [];
        foreach ($byMtime as $streams) {
            /** @var list<list<T>> $queues */
            $queues = [];
            foreach ($streams as $items) {
                usort($items, static function (array $a, array $b): int {
                    $fa = $a['file'];
                    $fb = $b['file'];

                    return (($b['streamSeq'] ?? -1) <=> ($a['streamSeq'] ?? -1))
                        ?: strcmp($fb['name'], $fa['name'])
                        ?: strcmp($fb['path'], $fa['path']);
                });
                $queues[] = array_column($items, 'file');
            }

            if (\count($queues) > 1) {
                usort($queues, static function (array $a, array $b): int {
                    $ha = $a[0];
                    $hb = $b[0];

                    return strcmp($hb['name'], $ha['name'])
                        ?: strcmp($hb['path'], $ha['path']);
                });
            }

            // Round-robin across streams within the same second so no single app
            // or higher PID can displace another stream before the window cap.
            $round = 0;
            while (true) {
                $picked = false;
                foreach ($queues as $queue) {
                    if (isset($queue[$round])) {
                        $ordered[] = $queue[$round];
                        $picked = true;
                    }
                }
                if (!$picked) {
                    break;
                }
                $round++;
            }
        }

        return $ordered;
    }
}
