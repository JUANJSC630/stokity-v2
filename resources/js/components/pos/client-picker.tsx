import { matchesWords } from '@/lib/text-search';
import type { Client } from '@/types';
import { Combobox, ComboboxButton, ComboboxInput, ComboboxOption, ComboboxOptions } from '@headlessui/react';
import { Check, ChevronsUpDown } from 'lucide-react';
import { type RefObject, useMemo, useState } from 'react';

const MAX_SHOWN = 50;

interface ClientPickerProps {
    clients: Client[];
    value: string;
    onChange: (id: string) => void;
    disabled?: boolean;
    inputRef?: RefObject<HTMLInputElement | null>;
}

/** The client of the sale: type any part of the name, the document or the phone. */
export function ClientPicker({ clients, value, onChange, disabled, inputRef }: ClientPickerProps) {
    const [query, setQuery] = useState('');
    const selected = clients.find((client) => String(client.id) === value) ?? null;
    const matches = useMemo(
        () => (query.trim() === '' ? clients : clients.filter((client) => matchesWords(query, [client.name, client.document, client.phone]))),
        [clients, query],
    );

    return (
        <Combobox
            immediate
            value={selected}
            by="id"
            onChange={(client: Client | null) => client && onChange(String(client.id))}
            onClose={() => setQuery('')}
            disabled={disabled}
        >
            <div className="relative min-w-0 flex-1">
                <ComboboxInput
                    ref={inputRef}
                    aria-label="Cliente"
                    placeholder="Nombre, documento o teléfono"
                    autoComplete="off"
                    displayValue={(client: Client | null) => client?.name ?? ''}
                    onChange={(event) => setQuery(event.target.value)}
                    onFocus={(event) => event.target.select()}
                    className="h-11 touch-target w-full truncate rounded-md border border-input bg-background pr-10 pl-3 text-base focus:ring-2 focus:ring-[var(--brand-primary)] focus:outline-none disabled:cursor-not-allowed disabled:opacity-50 lg:h-10 lg:text-sm"
                />
                <ComboboxButton
                    aria-label="Ver clientes"
                    className="absolute inset-y-0 right-0 flex touch-target w-11 items-center justify-center text-muted-foreground disabled:opacity-50 lg:w-10"
                >
                    <ChevronsUpDown className="size-4" aria-hidden="true" />
                </ComboboxButton>
            </div>
            <ComboboxOptions
                anchor={{ to: 'bottom start', gap: 4, padding: 8 }}
                className="z-50 max-h-72 w-[var(--input-width)] min-w-64 overflow-y-auto rounded-xl border border-border bg-popover p-1 text-popover-foreground shadow-xl empty:invisible"
            >
                {matches.slice(0, MAX_SHOWN).map((client) => (
                    <ComboboxOption
                        key={client.id}
                        value={client}
                        className="group flex touch-target min-h-11 cursor-pointer items-center gap-2 rounded-lg px-3 py-2 text-sm select-none data-focus:bg-muted lg:min-h-9"
                    >
                        <span className="min-w-0 flex-1">
                            <span className="block truncate font-medium">{client.name}</span>
                            {client.document && <span className="block truncate text-xs text-muted-foreground">{client.document}</span>}
                        </span>
                        <Check className="invisible size-4 shrink-0 group-data-selected:visible" aria-hidden="true" />
                    </ComboboxOption>
                ))}
                {matches.length === 0 && <p className="px-3 py-2 text-sm text-muted-foreground">Ningún cliente coincide</p>}
                {matches.length > MAX_SHOWN && (
                    <p className="px-3 py-2 text-xs text-muted-foreground">Hay {matches.length - MAX_SHOWN} más: escribe para encontrarlos</p>
                )}
            </ComboboxOptions>
        </Combobox>
    );
}
