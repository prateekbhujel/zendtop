<?php

declare(strict_types=1);

namespace ZendTop\Tui;

final class Theme
{
    /** @var array{0: int, 1: int, 2: int} */
    public const BG = [13, 17, 23];
    /** @var array{0: int, 1: int, 2: int} */
    public const SURFACE = [17, 22, 31];
    /** @var array{0: int, 1: int, 2: int} */
    public const BAR_BG = [22, 27, 36];
    /** @var array{0: int, 1: int, 2: int} */
    public const SELECT_BG = [29, 43, 66];
    /** @var array{0: int, 1: int, 2: int} */
    public const BORDER = [45, 56, 72];
    /** @var array{0: int, 1: int, 2: int} */
    public const BORDER_ACTIVE = [88, 166, 255];

    /** @var array{0: int, 1: int, 2: int} */
    public const TEXT = [230, 237, 243];
    /** @var array{0: int, 1: int, 2: int} */
    public const TEXT_BRIGHT = [245, 249, 255];
    /** @var array{0: int, 1: int, 2: int} */
    public const MUTED = [139, 148, 158];
    /** @var array{0: int, 1: int, 2: int} */
    public const SUBTLE = [84, 93, 108];

    /** @var array{0: int, 1: int, 2: int} */
    public const BRAND = [240, 146, 75];
    /** @var array{0: int, 1: int, 2: int} */
    public const ACCENT = [88, 166, 255];
    /** @var array{0: int, 1: int, 2: int} */
    public const TEAL = [57, 211, 184];
    /** @var array{0: int, 1: int, 2: int} */
    public const AMBER = [227, 179, 65];
    /** @var array{0: int, 1: int, 2: int} */
    public const PURPLE = [188, 140, 255];
    /** @var array{0: int, 1: int, 2: int} */
    public const GREEN = [63, 185, 80];
    /** @var array{0: int, 1: int, 2: int} */
    public const RED = [248, 113, 113];

    // Subtle dark pill badge backgrounds + crisp foregrounds
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_RED_BG = [64, 24, 29];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_RED_FG = [255, 138, 132];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_AMBER_BG = [56, 42, 18];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_AMBER_FG = [245, 204, 96];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_PURPLE_BG = [43, 30, 68];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_PURPLE_FG = [210, 168, 255];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_TEAL_BG = [18, 49, 46];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_TEAL_FG = [86, 224, 200];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_GREEN_BG = [20, 48, 32];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_GREEN_FG = [86, 211, 100];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_BLUE_BG = [24, 42, 68];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_BLUE_FG = [121, 192, 255];

    /** @var array{0: int, 1: int, 2: int} */
    public const HOT_LINE_BG = [54, 27, 32];
    /** @var array{0: int, 1: int, 2: int} */
    public const HOT_LINE_AMBER_BG = [48, 39, 22];
}
