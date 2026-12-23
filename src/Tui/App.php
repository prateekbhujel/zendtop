<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Export\HtmlFlamegraphExporter;
use ZendTop\Format;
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

        Ansi::setTrueColor($this->driver->supportsTrueColor());
        $this->driver->setTitle('zendtop - '.$profile->displayScript());
        if ($manageTerminal) {
            $this->driver->enter();
        }

        try {
            $dirty = true;
            $clearNext = !$manageTerminal;
            $lastSize = $this->driver->size();

            while (true) {
                $size = $this->driver->size();
                if ($size !== $lastSize) {
                    $lastSize = $size;
                    $dirty = true;
                    $clearNext = true;
                }

                if ($dirty) {
                    $this->driver->write(DashboardRenderer::renderFrame($state, $size['cols'], $size['rows'], $clearNext));
                    $dirty = false;
                    $clearNext = false;
                }

                $key = $this->driver->readKey(0.05);
                if (null === $key) {
                    continue;
                }
                if ('resize' === $key) {
                    $lastSize = $this->driver->size();
                    $dirty = true;
                    $clearNext = true;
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

        if ("\x03" === $key) {
            return false;
        }
        if (DashboardRenderer::tooSmall($cols, $rows)) {
            return 'q' !== $key;
        }

        if ($state->searching) {
            if ('escape' === $key) {
                $state->searching = false;
                $state->searchQuery = '';
                $this->resetListScroll($state);

                return true;
            }
            if ('enter' === $key) {
                $state->searching = false;

                return true;
            }
            if ('backspace' === $key) {
                $state->searchQuery = Format::strSub($state->searchQuery, 0, max(0, Format::strLen($state->searchQuery) - 1));
                $this->resetListScroll($state);

                return true;
            }
            if (1 === \strlen($key) && \ord($key) >= 32 && \ord($key) < 127) {
                $state->searchQuery .= $key;
                $this->resetListScroll($state);
            }

            return true;
        }

        if ('q' === $key) {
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
        if ('backtab' === $key) {
            $maxTab = null !== $state->diff ? AppState::TAB_DIFF : AppState::TAB_SQL;
            $state->tab = 1 === $state->tab ? $maxTab : $state->tab - 1;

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
            $html = HtmlFlamegraphExporter::export($state->profile, $state->diff);
            $prefix = null !== $state->diff ? 'zendtop-diff' : 'zendtop-flamegraph';
            $outPath = self::uniqueExportPath(getcwd() ?: sys_get_temp_dir(), $prefix);
            if (\strlen($html) !== @file_put_contents($outPath, $html)) {
                $outPath = self::uniqueExportPath(sys_get_temp_dir(), $prefix.'-'.getmypid());
                if (\strlen($html) !== @file_put_contents($outPath, $html)) {
                    $state->flashMessage = 'Cannot write HTML to the current or temporary directory.';

                    return true;
                }
            }
            $state->flashMessage = 'Exported HTML -> '.$outPath;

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
            } elseif ('pagedown' === $key) {
                $state->sqlCursor += 8;
            } elseif ('pageup' === $key) {
                $state->sqlCursor = max(0, $state->sqlCursor - 8);
            } elseif ('home' === $key) {
                $state->sqlCursor = 0;
                $state->sqlScroll = 0;
            } elseif ('end' === $key) {
                $state->sqlCursor = PHP_INT_MAX;
            } elseif ('escape' === $key) {
                $state->searchQuery = '';
                $this->resetListScroll($state);
            }

            return true;
        }

        if (AppState::TAB_DIFF === $state->tab) {
            if ('down' === $key || 'j' === $key) {
                $state->diffCursor++;
            } elseif ('up' === $key || 'k' === $key) {
                $state->diffCursor = max(0, $state->diffCursor - 1);
            } elseif ('pagedown' === $key) {
                $state->diffCursor += 8;
            } elseif ('pageup' === $key) {
                $state->diffCursor = max(0, $state->diffCursor - 8);
            } elseif ('home' === $key) {
                $state->diffCursor = 0;
                $state->diffScroll = 0;
            } elseif ('end' === $key) {
                $state->diffCursor = PHP_INT_MAX;
            } elseif ('escape' === $key) {
                $state->searchQuery = '';
                $this->resetListScroll($state);
            }
        }

        return true;
    }

    private function resetListScroll(AppState $state): void
    {
        $state->overviewCursor = 0;
        $state->overviewFuncScroll = 0;
        $state->sqlCursor = 0;
        $state->sqlScroll = 0;
        $state->diffCursor = 0;
        $state->diffScroll = 0;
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
        } elseif ('home' === $key) {
            $state->overviewCursor = 0;
            $state->overviewFuncScroll = 0;
        } elseif ('end' === $key) {
            $state->overviewCursor = PHP_INT_MAX;
        } elseif ('escape' === $key) {
            $state->searchQuery = '';
            $this->resetListScroll($state);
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
                if (null !== $d->httpGroupIndex) {
                    $state->tab = AppState::TAB_SQL;
                    $state->sqlCursor = \count($p->sqlGroups()) + $d->httpGroupIndex;
                    $state->sqlScroll = 0;

                    return true;
                }
                if (null !== $d->redisGroupIndex) {
                    $state->tab = AppState::TAB_SQL;
                    $state->sqlCursor = \count($p->sqlGroups()) + \count($p->httpGroups()) + $d->redisGroupIndex;
                    $state->sqlScroll = 0;

                    return true;
                }
                if (null !== $d->funcId) {
                    $nodeId = Diagnostic::KIND_SESSION === $d->kind ? $p->sessionNodeId : -1;
                    $this->openFunction($state, $d->funcId, Diagnostic::KIND_MEMORY === $d->kind ? 'memory' : 'time', $nodeId);
                }
            } else {
                $funcs = $p->sortedFuncs($state->sortBy);
                if ($state->hideVendor) {
                    $funcs = array_values(array_filter(
                        $funcs,
                        static fn (FunctionStat $f): bool => !$f->isVendorOrCore(),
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
                    $this->openFunction($state, $func->id, $state->sortMetric());
                }
            }
        }

        return true;
    }

    private function openFunction(AppState $state, int $id, string $metric, int $nodeId = -1): void
    {
        $node = $state->profile->nodes[$nodeId] ?? $state->profile->hottestNodeForFunc($id, $metric);
        if (null === $node) {
            $state->flashMessage = 'No call frame recorded.';

            return;
        }
        $state->metricMode = $node->inclAlloc > 0 ? $metric : 'time';
        $state->zoomStack = [$node];
        $state->flameDepth = 0;
        $state->flameIndex = 0;
        $state->tab = AppState::TAB_FLAME;
    }

    private function handleFlameKey(AppState $state, string $key, int $cols, int $rows): bool
    {
        $layout = DashboardRenderer::flameLayout($state, $cols, $rows);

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

    private static function uniqueExportPath(string $dir, string $prefix): string
    {
        $base = rtrim($dir, '/\\').\DIRECTORY_SEPARATOR.$prefix.'-'.date('Ymd-His');
        $path = $base.'.html';
        for ($i = 2; file_exists($path); $i++) {
            $path = $base.'-'.$i.'.html';
        }

        return $path;
    }
}
