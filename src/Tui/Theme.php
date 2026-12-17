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
    public const SELECT_BG = [33, 51, 80];
    /** @var array{0: int, 1: int, 2: int} */
    public const BORDER = [66, 80, 102];
    /** @var array{0: int, 1: int, 2: int} */
    public const BORDER_ACTIVE = [96, 172, 255];

    /** @var array{0: int, 1: int, 2: int} */
    public const TEXT = [232, 239, 245];
    /** @var array{0: int, 1: int, 2: int} */
    public const TEXT_BRIGHT = [248, 251, 255];
    /** @var array{0: int, 1: int, 2: int} */
    public const MUTED = [154, 165, 178];
    /** @var array{0: int, 1: int, 2: int} */
    public const SUBTLE = [125, 136, 152];

    /** @var array{0: int, 1: int, 2: int} */
    public const BRAND = [245, 158, 86];
    /** @var array{0: int, 1: int, 2: int} */
    public const ACCENT = [96, 172, 255];
    /** @var array{0: int, 1: int, 2: int} */
    public const TEAL = [64, 218, 192];
    /** @var array{0: int, 1: int, 2: int} */
    public const AMBER = [235, 188, 72];
    /** @var array{0: int, 1: int, 2: int} */
    public const PURPLE = [196, 152, 255];
    /** @var array{0: int, 1: int, 2: int} */
    public const GREEN = [74, 200, 92];
    /** @var array{0: int, 1: int, 2: int} */
    public const RED = [252, 122, 122];

    // Subtle dark pill badge backgrounds + crisp foregrounds
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_RED_BG = [72, 26, 32];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_RED_FG = [255, 150, 144];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_AMBER_BG = [62, 46, 18];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_AMBER_FG = [250, 212, 108];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_PURPLE_BG = [48, 33, 76];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_PURPLE_FG = [218, 178, 255];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_TEAL_BG = [18, 54, 50];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_TEAL_FG = [96, 232, 208];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_GREEN_BG = [20, 54, 34];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_GREEN_FG = [96, 222, 112];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_BLUE_BG = [26, 46, 76];
    /** @var array{0: int, 1: int, 2: int} */
    public const PILL_BLUE_FG = [132, 200, 255];

    /** @var array{0: int, 1: int, 2: int} */
    public const HOT_LINE_BG = [58, 29, 35];
    /** @var array{0: int, 1: int, 2: int} */
    public const HOT_LINE_AMBER_BG = [52, 42, 22];
}
