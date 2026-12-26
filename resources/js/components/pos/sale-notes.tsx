import { StickyNote } from 'lucide-react';
import { useState } from 'react';

const MAX_LENGTH = 500;

/** Optional notes of the sale; the box takes room only when it is used. */
export function SaleNotes({ value, onChange }: { value: string; onChange: (value: string) => void }) {
    const [opened, setOpened] = useState(false);

    if (!opened && value === '') {
        return (
            <button
                type="button"
                onClick={() => setOpened(true)}
                className="flex min-h-11 items-center gap-1.5 px-3 text-sm text-muted-foreground hover:text-foreground md:min-h-9 md:text-xs"
            >
                <StickyNote className="size-4" aria-hidden="true" />
                Agregar nota
            </button>
        );
    }

    return (
        <div className="px-3 pb-3">
            <textarea
                aria-label="Nota de la venta"
                placeholder="Nota de la venta (sale en el ticket)"
                value={value}
                onChange={(event) => onChange(event.target.value)}
                maxLength={MAX_LENGTH}
                rows={2}
                autoFocus={opened}
                className="w-full rounded-lg border border-border/60 bg-background p-2.5 text-base focus:ring-2 focus:ring-[var(--brand-primary)] focus:outline-none md:text-sm"
            />
        </div>
    );
}
