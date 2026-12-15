<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Export\HtmlFlamegraphExporter;
use ZendTop\Profile\Profile;
use ZendTop\Profile\ProfileDiff;
use ZendTop\Terminal\TerminalDriver;

final class App
{
    public function __construct(
        private readonly TerminalDriver $driver,
    ) {}

    public function run(Profile $profile, ?ProfileDiff $diff = null, ?int $initialTab = null): void
    {
        $state = new AppState($profile, $diff, $this->driver->backendName(), $initialTab);

        $this->driver->setTitle('zendtop - '.$profile->displayScript());
        $this->driver->enter();

        try {
            $dirty = true;
            $lastSize = $this->driver->size();

            while (true) {
                $size = $this->driver->size();
                if ($size !== $lastSize) {
                    $lastSize = $size;
                    $dirty = true;
                }

                if ($dirty) {
                    $this->driver->write(DashboardRenderer::renderFrame($state, $size['cols'], $size['rows']));
                    $dirty = false;
                }

                $key = $this->driver->readKey(0.05);
                if (null === $key) {
                    continue;
                }

                if (!$this->handleKey($state, $key, $size['cols'], $size['rows'])) {
                    break;
                }
                $dirty = true;
            }
        } finally {
            $this->driver->leave();
        }
    }

    public function handleKey(AppState $state, string $key, int $cols, int $rows): bool
    {
        $state->flashMessage = null;

        if ($state->searching) {
            if ('escape' === $key) {
                $state->searching = false;
                $state->searchQuery = '';

                return true;
            }
            if ('enter' === $key) {
                $state->searching = false;

                return true;
            }
            if ('backspace' === $key) {
                $state->searchQuery = mb_substr($state->searchQuery, 0, max(0, mb_strlen($state->searchQuery) - 1));

                return true;
            }
            if (1 === \strlen($key) && \ord($key) >= 32 && \ord($key) < 127) {
                $state->searchQuery .= $key;
            }

            return true;
        }

        if ('q' === $key || "\x03" === $key) {
            return false;
        }

        if ('/' === $key) {
            $state->searching = true;

            return true;
        }

        if ('1' === $key) {
            $state->tab = AppState::TAB_FLAME;

            return true;
        }
        if ('2' === $key) {
            $state->tab = AppState::TAB_HOTSPOTS;

            return true;
        }
        if ('3' === $key) {
            $state->tab = AppState::TAB_SQL;

            return true;
        }
        if ('4' === $key && null !== $state->diff) {
            $state->tab = AppState::TAB_DIFF;

            return true;
        }
        if ('tab' === $key) {
            $maxTab = null !== $state->diff ? AppState::TAB_DIFF : AppState::TAB_SQL;
            $state->tab = ($state->tab % $maxTab) + 1;

            return true;
        }

        if ('m' === $key) {
            $state->toggleMetricMode();

            return true;
        }

        if ('s' === $key) {
            $state->cycleSort();

            return true;
        }

        if ('e' === $key) {
            $outPath = getcwd().'/zendtop-flamegraph.html';
            file_put_contents($outPath, HtmlFlamegraphExporter::export($state->profile));
            $state->flashMessage = 'Exported interactive HTML flamegraph -> '.$outPath;

            return true;
        }

        if (AppState::TAB_FLAME === $state->tab) {
            $chartHeight = max(4, $rows - 9);
            $layout = FlamegraphLayout::build($state->activeRoots(), $state->metricMode, max(20, $cols - 2), $chartHeight);

            if ('down' === $key || 'j' === $key) {
                if (isset($layout[$state->flameDepth + 1])) {
                    $state->flameDepth++;
                    $state->flameIndex = min($state->flameIndex, \count($layout[$state->flameDepth]) - 1);
                }
            } elseif ('up' === $key || 'k' === $key) {
                if ($state->flameDepth > 0) {
                    $state->flameDepth--;
                    $state->flameIndex = min($state->flameIndex, max(0, \count($layout[$state->flameDepth] ?? []) - 1));
                }
            } elseif ('right' === $key || 'l' === $key) {
                $rowCount = \count($layout[$state->flameDepth] ?? []);
                if ($state->flameIndex + 1 < $rowCount) {
                    $state->flameIndex++;
                }
            } elseif ('left' === $key || 'h' === $key) {
                if ($state->flameIndex > 0) {
                    $state->flameIndex--;
                }
            } elseif ('enter' === $key) {
                $span = $layout[$state->flameDepth][$state->flameIndex] ?? null;
                if (null !== $span) {
                    $state->zoomStack[] = $span->node;
                    $state->flameDepth = 0;
                    $state->flameIndex = 0;
                }
            } elseif ('backspace' === $key) {
                if ([] !== $state->zoomStack) {
                    array_pop($state->zoomStack);
                    $state->flameDepth = 0;
                    $state->flameIndex = 0;
                }
            } elseif ('escape' === $key) {
                $state->zoomStack = [];
                $state->searchQuery = '';
                $state->flameDepth = 0;
                $state->flameIndex = 0;
            }

            return true;
        }

        if (AppState::TAB_HOTSPOTS === $state->tab) {
            if ('down' === $key || 'j' === $key) {
                $state->hotspotCursor++;
            } elseif ('up' === $key || 'k' === $key) {
                $state->hotspotCursor = max(0, $state->hotspotCursor - 1);
            } elseif ('pagedown' === $key) {
                $state->hotspotCursor += 10;
            } elseif ('pageup' === $key) {
                $state->hotspotCursor = max(0, $state->hotspotCursor - 10);
            } elseif ('escape' === $key) {
                $state->searchQuery = '';
            }

            return true;
        }

        if (AppState::TAB_SQL === $state->tab) {
            if ('down' === $key || 'j' === $key) {
                $state->sqlCursor++;
            } elseif ('up' === $key || 'k' === $key) {
                $state->sqlCursor = max(0, $state->sqlCursor - 1);
            } elseif ('escape' === $key) {
                $state->searchQuery = '';
            }

            return true;
        }

        if (AppState::TAB_DIFF === $state->tab) {
            if ('down' === $key || 'j' === $key) {
                $state->diffCursor++;
            } elseif ('up' === $key || 'k' === $key) {
                $state->diffCursor = max(0, $state->diffCursor - 1);
            }
        }

        return true;
    }
}
