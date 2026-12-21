<?php

namespace App\Services\Printing;

use Illuminate\Http\Request;

/**
 * How a printer wants the paper moved around each ticket: the margin before the first line, the
 * feed after the last one and the way it cuts. Printers differ (some pull the paper back after a
 * cut and lose the first lines of the next ticket), so each computer keeps its own profile and
 * sends it with every print request. Without one, the defaults below are what every ticket used
 * until now, so a computer that never calibrates prints exactly as before.
 */
final class PrintProfile
{
    /** The printer feeds the paper to the blade by itself, then cuts (GS V 65): how tickets were cut so far. */
    public const CUT_TO_BLADE = 'to_blade';

    /** Cuts where the paper stands (GS V 1), after the feed of the profile. */
    public const CUT_IN_PLACE = 'in_place';

    /** No cut command: the paper is torn by hand. */
    public const CUT_NONE = 'none';

    public const CUTS = [self::CUT_TO_BLADE, self::CUT_IN_PLACE, self::CUT_NONE];

    /** A unit is one ESC J 24 feed: 24 dots, about 3 mm at 203 DPI. */
    public const MAX_UNITS = 16;

    public function __construct(
        public readonly int $topUnits = 4,
        public readonly int $feedUnits = 8,
        public readonly string $cut = self::CUT_TO_BLADE,
    ) {}

    /** Reads `top`, `feed` and `cut` from the query or the body; anything missing or invalid keeps its default. */
    public static function fromRequest(Request $request): self
    {
        $default = new self;
        $cut = $request->input('cut');

        return new self(
            topUnits: self::units($request->input('top'), $default->topUnits),
            feedUnits: self::units($request->input('feed'), $default->feedUnits),
            cut: is_string($cut) && in_array($cut, self::CUTS, true) ? $cut : $default->cut,
        );
    }

    private static function units(mixed $value, int $default): int
    {
        if (! is_numeric($value)) {
            return $default;
        }

        return max(0, min(self::MAX_UNITS, (int) $value));
    }
}
