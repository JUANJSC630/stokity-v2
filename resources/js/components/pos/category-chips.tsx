import { cn } from '@/lib/utils';
import { type KeyboardEvent, useRef, useState } from 'react';

const CHIP =
    'flex h-11 shrink-0 items-center rounded-full border px-3.5 text-xs font-medium whitespace-nowrap transition-colors lg:h-8 lg:px-3 touch-target';
const CHIP_ON = 'border-[var(--brand-primary)]/50 bg-[var(--brand-primary-soft)] text-[var(--brand-primary)]';
const CHIP_OFF = 'border-border/60 bg-card text-muted-foreground hover:bg-muted';

const MOVES: Record<string, (index: number, count: number) => number> = {
    ArrowRight: (index, count) => (index + 1) % count,
    ArrowLeft: (index, count) => (index - 1 + count) % count,
    Home: () => 0,
    End: (_, count) => count - 1,
};

interface CategoryChipsProps {
    chips: { key: string; label: string; selected: boolean; onSelect: () => void }[];
}

/** The category filters as a single Tab stop: the arrows move between them, so the keyboard does not cross them one by one. */
export function CategoryChips({ chips }: CategoryChipsProps) {
    const [focused, setFocused] = useState<number | null>(null);
    const buttons = useRef<(HTMLButtonElement | null)[]>([]);
    const selected = Math.max(
        0,
        chips.findIndex((chip) => chip.selected),
    );
    const tabStop = focused !== null && focused < chips.length ? focused : selected;

    const onKeyDown = (event: KeyboardEvent, index: number) => {
        const move = MOVES[event.key];
        if (!move) return;
        event.preventDefault();
        buttons.current[move(index, chips.length)]?.focus();
    };

    return (
        <div
            role="toolbar"
            aria-label="Filtrar por categoría"
            className="-mx-3 mt-2 flex gap-2 overflow-x-auto px-3 pb-1 [scrollbar-width:none] 2xl:mx-0 2xl:flex-wrap 2xl:overflow-visible 2xl:px-0 [&::-webkit-scrollbar]:hidden"
        >
            {chips.map((chip, index) => (
                <button
                    key={chip.key}
                    ref={(button) => {
                        buttons.current[index] = button;
                    }}
                    type="button"
                    tabIndex={index === tabStop ? 0 : -1}
                    aria-pressed={chip.selected}
                    onClick={chip.onSelect}
                    onFocus={() => setFocused(index)}
                    onBlur={() => setFocused(null)}
                    onKeyDown={(event) => onKeyDown(event, index)}
                    className={cn(CHIP, chip.selected ? CHIP_ON : CHIP_OFF)}
                >
                    {chip.label}
                </button>
            ))}
        </div>
    );
}
