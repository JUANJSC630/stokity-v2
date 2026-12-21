<?php

namespace App\Services\Printing;

use Illuminate\Http\Request;

/**
 * How a printer wants the paper moved around each ticket: the margin before the first line, the
 * feed after the last one and the way it cuts. Printers differ (some pull the paper back after a
 * cut and lose the first lines of the next ticket), so each computer keeps its own profile and
 * sends it with every print request. Without one, the defaults below apply.
 *
 * `padBytes` covers a printer that throws away the first packet (64 bytes) of every job, which cut
 * the start of every ticket: the ticket starts with that many NUL bytes, which ESC/POS ignores, so
 * what is thrown away is only padding. It is on by default so no computer has to be calibrated;
 * a profile with 0 turns it off.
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

    /** Most blank bytes a ticket may start with. */
    public const MAX_PAD_BYTES = 256;

    /** A full USB packet: what the printers seen so far throw away at the start of every job. */
    public const DEFAULT_PAD_BYTES = 64;

    public function __construct(
        public readonly int $topUnits = 4,
        public readonly int $feedUnits = 8,
        public readonly string $cut = self::CUT_TO_BLADE,
        public readonly int $padBytes = self::DEFAULT_PAD_BYTES,
    ) {}

    /** Reads `top`, `feed`, `cut` and `pad` from the query or the body; anything missing or invalid keeps its default. */
    public static function fromRequest(Request $request): self
    {
        $default = new self;
        $cut = $request->input('cut');

        return new self(
            topUnits: self::units($request->input('top'), $default->topUnits),
            feedUnits: self::units($request->input('feed'), $default->feedUnits),
            cut: is_string($cut) && in_array($cut, self::CUTS, true) ? $cut : $default->cut,
            padBytes: self::units($request->input('pad'), $default->padBytes, self::MAX_PAD_BYTES),
        );
    }

    private static function units(mixed $value, int $default, int $max = self::MAX_UNITS): int
    {
        if (! is_numeric($value)) {
            return $default;
        }

        return max(0, min($max, (int) $value));
    }
}
