<?php

declare(strict_types=1);

namespace ZendTop\Tui;

final class Theme
{
    /** Default terminal background (respects dark, light, and transparent themes). */
    public const BG = null;
    public const SURFACE = null;
    public const BAR_BG = null;
    public const SELECT_BG = null;

    /** Default terminal foreground (normal and bold emphasis) for dark + light readability. */
    public const TEXT = null;
    /** @var array{0: int, 1: int, 2: int} Sentinel rendered as bold default terminal foreground (\e[1;39m). */
    public const TEXT_BRIGHT = [-1, -1, -1];

    /** @var array{0: int, 1: int, 2: int} Text painted inside colored flamegraph bars. */
    public const BAR_TEXT = [245, 243, 248];
    /** @var array{0: int, 1: int, 2: int} Text painted inside dimmed vendor flamegraph bars. */
    public const BAR_VENDOR_TEXT = [210, 208, 218];
    /** @var array{0: int, 1: int, 2: int} High-contrast white text on crimson/teal bar fills. */
    public const BAR_ALERT_TEXT = [255, 255, 255];

    /** @var array{0: int, 1: int, 2: int} Balanced neutral hairlines and secondary text (dark + light). */
    public const BORDER = [104, 102, 116];
    /** @var array{0: int, 1: int, 2: int} */
    public const BORDER_ACTIVE = [120, 118, 132];
    /** @var array{0: int, 1: int, 2: int} */
    public const MUTED = [120, 118, 132];
    /** @var array{0: int, 1: int, 2: int} */
    public const SUBTLE = [112, 110, 124];

    /** @var array{0: int, 1: int, 2: int} Crimson ink (#fa304b): alerts ([SUBQ], [SCAN], [N+1]), brand top, active focus. */
    public const CRIMSON = [250, 48, 75];
    /** @var array{0: int, 1: int, 2: int} */
    public const RED = [250, 48, 75];

    /** @var array{0: int, 1: int, 2: int} Warm ember accent for primary non-alert highlights and app bars. */
    public const BRAND = [198, 92, 36];
    /** @var array{0: int, 1: int, 2: int} */
    public const ACCENT = [198, 92, 36];
    /** @var array{0: int, 1: int, 2: int} */
    public const TEAL = [28, 138, 132];
    /** @var array{0: int, 1: int, 2: int} */
    public const HTTP = [54, 126, 194];
    /** @var array{0: int, 1: int, 2: int} */
    public const AMBER = [176, 118, 18];
    /** @var array{0: int, 1: int, 2: int} */
    public const PURPLE = [148, 96, 194];
    /** @var array{0: int, 1: int, 2: int} */
    public const GREEN = [36, 142, 78];

    /** @var array{0: int, 1: int, 2: int} Balanced syntax highlight colors readable on dark and light backgrounds. */
    public const SYN_STRING = [52, 138, 82];
    /** @var array{0: int, 1: int, 2: int} */
    public const SYN_VAR = [54, 126, 194];

    /** @var array{0: int, 1: int, 2: int} Accent foreground used to mark hot source lines without dark box fills. */
    public const HOT_LINE_BG = self::CRIMSON;
    /** @var array{0: int, 1: int, 2: int} */
    public const HOT_LINE_AMBER_BG = self::BRAND;
}
