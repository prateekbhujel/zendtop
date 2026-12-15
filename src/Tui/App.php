<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Export\HtmlFlamegraphExporter;
use ZendTop\Profile\Diagnostic;
use ZendTop\Profile\FunctionStat;
use ZendTop\Profile\Profile;
use ZendTop\Profile\ProfileDiff;
use ZendTop\Terminal\TerminalDriver;

final class App
{
    public function __construct(
        private readonly TerminalDriver $driver,
    ) {}

    public function run(Profile $profile, ?ProfileDiff $diff = null, ?int $initialTab = null, bool $manageTerminal = true): void
    {
        $state = new AppState($profile, $diff, $this->driver->backendName(), $initialTab);

        $this->driver->setTitle('zendtop - '.$profile->displayScript());
        if ($manageTerminal) {
            $this->driver->enter();
        }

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
            if ($manageTerminal) {
                $this->driver->leave();
            }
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
            $state->tab = AppState::TAB_OVERVIEW;

            return true;
        }
        if ('2' === $key) {
            $state->tab = AppState::TAB_FLAME;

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

        if ('m' === $key && AppState::TAB_FLAME === $state->tab) {
            $state->toggleMetricMode();

            return true;
        }

        if ('s' === $key && AppState::TAB_OVERVIEW === $state->tab) {
            $state->cycleSort();

            return true;
        }

        if ('v' === $key && AppState::TAB_OVERVIEW === $state->tab) {
            $state->hideVendor = !$state->hideVendor;
            $state->overviewFuncScroll = 0;

            return true;
        }

        if ('e' === $key) {
            $outPath = getcwd().'/zendtop-flamegraph.html';
            file_put_contents($outPath, HtmlFlamegraphExporter::export($state->profile));
            $state->flashMessage = 'Exported HTML flamegraph -> '.$outPath;

            return true;
        }

        if (AppState::TAB_OVERVIEW === $state->tab) {
            return $this->handleOverviewKey($state, $key);
        }

        if (AppState::TAB_FLAME === $state->tab) {
            return $this->handleFlameKey($state, $key, $cols, $rows);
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
            } elseif ('escape' === $key) {
                $state->searchQuery = '';
            }
        }

        return true;
    }

    private function handleOverviewKey(AppState $state, string $key): bool
    {
        if ('down' === $key || 'j' === $key) {
            $state->overviewCursor++;
        } elseif ('up' === $key || 'k' === $key) {
            $state->overviewCursor = max(0, $state->overviewCursor - 1);
        } elseif ('pagedown' === $key) {
            $state->overviewCursor += 8;
        } elseif ('pageup' === $key) {
            $state->overviewCursor = max(0, $state->overviewCursor - 8);
        } elseif ('escape' === $key) {
            $state->searchQuery = '';
        } elseif ('enter' === $key) {
            $p = $state->profile;
            $query = strtolower($state->searchQuery);
            $diags = '' === $query ? $p->diagnostics() : [];
            $diagCount = \count($diags);

            if ($state->overviewCursor < $diagCount) {
                $d = $diags[$state->overviewCursor];
                if (null !== $d->sqlGroupIndex) {
                    $state->tab = AppState::TAB_SQL;
                    $state->sqlCursor = $d->sqlGroupIndex;
                    $state->sqlScroll = 0;

                    return true;
                }
                if (null !== $d->funcId) {
                    $node = $p->hottestNodeForFunc($d->funcId);
                    if (null !== $node) {
                        $state->zoomStack = [$node];
                        $state->flameDepth = 0;
                        $state->flameIndex = 0;
                    }
                    if (Diagnostic::KIND_MEMORY === $d->kind) {
                        $state->metricMode = 'memory';
                    }
                    $state->tab = AppState::TAB_FLAME;

                    return true;
                }
            } else {
                $funcs = $p->sortedFuncs($state->sortBy);
                if ($state->hideVendor) {
                    $funcs = array_values(array_filter(
                        $funcs,
                        static fn (FunctionStat $f): bool => !str_contains($f->file, '/vendor/') && !str_contains($f->file, '\\vendor\\'),
                    ));
                }
                if ('' !== $query) {
                    $funcs = array_values(array_filter(
                        $funcs,
                        static fn (FunctionStat $f): bool => str_contains(strtolower($f->name), $query) || str_contains(strtolower($f->file), $query),
                    ));
                }
                $func = $funcs[$state->overviewCursor - $diagCount] ?? null;
                if (null !== $func) {
                    $node = $p->hottestNodeForFunc($func->id);
                    if (null !== $node) {
                        $state->zoomStack = [$node];
                        $state->flameDepth = 0;
                        $state->flameIndex = 0;
                    }
                    $state->tab = AppState::TAB_FLAME;
                }
            }
        }

        return true;
    }

    private function handleFlameKey(AppState $state, string $key, int $cols, int $rows): bool
    {
        $innerCols = max(78, $cols - 2);
        $bodyHeight = max(20, $rows - 2);
        $maxCapTopH = max(10, (int) round($bodyHeight * 0.56));
        $layout = FlamegraphLayout::build($state->activeRoots(), $state->metricMode, max(20, $innerCols - 4), max(4, $maxCapTopH - 5));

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
}
