import { Badge } from '@/components/ui/badge';
import { Checkbox } from '@/components/ui/checkbox';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { cn } from '@/lib/utils';
import { ChevronDown } from 'lucide-react';
import { useState } from 'react';

export interface PermissionMeta {
    module: string;
    label: string;
    type?: 'action' | 'field';
    requires?: string[];
}

export type PermissionsByModule = Record<string, Record<string, PermissionMeta>>;

const MODULE_LABELS: Record<string, string> = {
    dashboard: 'Dashboard',
    pos: 'Punto de venta',
    products: 'Productos',
    categories: 'Categorías',
    clients: 'Clientes',
    sales: 'Ventas',
    credits: 'Créditos',
    wholesale: 'Mayorista',
    suppliers: 'Proveedores',
    stock_movements: 'Movimientos de stock',
    batches: 'Lotes y vencimientos',
    controlled_drugs: 'Control especial',
    commissions: 'Comisiones',
    einvoicing: 'Facturación electrónica',
    payment_methods: 'Métodos de pago',
    cash_sessions: 'Caja',
    finances: 'Finanzas',
    expenses: 'Gastos',
    reports: 'Reportes',
    users: 'Usuarios',
    branches: 'Sucursales',
    settings: 'Configuración',
};

function flatten(byModule: PermissionsByModule): Record<string, PermissionMeta> {
    const flat: Record<string, PermissionMeta> = {};
    for (const perms of Object.values(byModule)) {
        Object.assign(flat, perms);
    }
    return flat;
}

/** The selected permissions that list `name` among what they require. */
function directDependentsOf(name: string, selected: Set<string>, catalog: Record<string, PermissionMeta>): string[] {
    return [...selected].filter((candidate) => (catalog[candidate]?.requires ?? []).includes(name));
}

function labels(names: string[], catalog: Record<string, PermissionMeta>): string {
    return names.map((name) => catalog[name]?.label ?? name).join(', ');
}

/** `name` plus every permission it requires, transitively. */
function withDependencies(name: string, catalog: Record<string, PermissionMeta>): string[] {
    const result = new Set<string>([name]);
    const queue = [name];
    while (queue.length > 0) {
        const current = queue.shift()!;
        for (const dep of catalog[current]?.requires ?? []) {
            if (!result.has(dep)) {
                result.add(dep);
                queue.push(dep);
            }
        }
    }
    return [...result];
}

interface PermissionMatrixProps {
    permissionsByModule: PermissionsByModule;
    selected: Set<string>;
    onChange: (next: Set<string>) => void;
    disabled?: boolean;
}

/** What the matrix did on its own after the last click, shown next to the permission (or module) that was clicked. */
interface Notice {
    target: string;
    text: string;
}

const DESKTOP_MIN_WIDTH = 768;

interface ModuleSectionProps {
    module: string;
    perms: Record<string, PermissionMeta>;
    selected: Set<string>;
    catalog: Record<string, PermissionMeta>;
    notice: Notice | null;
    disabled?: boolean;
    onToggle: (name: string, checked: boolean) => void;
    onToggleAll: (module: string, names: string[], checked: boolean) => void;
}

function NoticeText({ children }: { children: string }) {
    return (
        <p role="status" className="text-xs font-medium text-amber-700 dark:text-amber-400">
            {children}
        </p>
    );
}

function ModuleSection({ module, perms, selected, catalog, notice, disabled, onToggle, onToggleAll }: ModuleSectionProps) {
    const names = Object.keys(perms);
    const count = names.filter((name) => selected.has(name)).length;
    const allChecked = count === names.length;
    // Phones start with only the modules that already hold a permission open; larger screens show everything.
    const [open, setOpen] = useState(() => (typeof window !== 'undefined' && window.innerWidth >= DESKTOP_MIN_WIDTH) || count > 0);
    const label = MODULE_LABELS[module] ?? module;
    const panelId = `permissions-${module}`;

    return (
        <section className="rounded-xl border">
            <h3>
                <button
                    type="button"
                    aria-expanded={open}
                    aria-controls={panelId}
                    onClick={() => setOpen((current) => !current)}
                    className="flex min-h-12 w-full items-center gap-3 px-3 text-left"
                >
                    <ChevronDown className={cn('size-4 shrink-0 text-muted-foreground transition-transform duration-200', !open && '-rotate-90')} />
                    <span className="flex-1 text-sm font-semibold text-foreground">{label}</span>
                    <span className={cn('text-xs tabular-nums', count > 0 ? 'font-medium text-foreground' : 'text-muted-foreground')}>
                        {count}/{names.length}
                    </span>
                </button>
            </h3>
            {open && (
                <div id={panelId} className="border-t px-3 pb-2">
                    <div className="flex items-center justify-end gap-3 pt-1">
                        {notice?.target === module && <NoticeText>{notice.text}</NoticeText>}
                        <button
                            type="button"
                            disabled={disabled}
                            onClick={() => onToggleAll(module, names, !allChecked)}
                            aria-label={`${allChecked ? 'Quitar todos los permisos de' : 'Seleccionar todos los permisos de'} ${label}`}
                            className="flex min-h-11 items-center px-1 text-xs font-medium text-[var(--brand-primary)] underline-offset-2 hover:underline disabled:opacity-50 sm:min-h-8"
                        >
                            {allChecked ? 'Quitar todo' : 'Seleccionar todo'}
                        </button>
                    </div>
                    <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2 lg:grid-cols-3">
                        {Object.entries(perms).map(([name, meta]) => {
                            const isChecked = selected.has(name);
                            const requires = meta.requires ?? [];
                            const missingDeps = requires.filter((dep) => !selected.has(dep));
                            const neededBy = isChecked ? directDependentsOf(name, selected, catalog) : [];
                            const hint =
                                isChecked && missingDeps.length > 0
                                    ? `Falta: ${labels(missingDeps, catalog)}. Se agrega al guardar.`
                                    : neededBy.length > 0
                                      ? `Lo necesita: ${labels(neededBy, catalog)}`
                                      : null;
                            const hintId = `permission-${name}-hint`;

                            return (
                                <div key={name} className="flex flex-col py-2 sm:py-1.5">
                                    <label className="flex min-h-7 items-start gap-3 text-sm sm:min-h-0 sm:gap-2">
                                        <Checkbox
                                            checked={isChecked}
                                            disabled={disabled}
                                            onCheckedChange={(checked) => onToggle(name, checked === true)}
                                            aria-describedby={hint ? hintId : undefined}
                                            className="mt-0.5 size-5 sm:size-4"
                                        />
                                        <span className="flex items-center gap-1.5">
                                            {meta.label}
                                            {meta.type === 'field' && (
                                                <Tooltip>
                                                    <TooltipTrigger asChild>
                                                        <Badge variant="outline" className="px-1 py-0 text-[10px] font-normal">
                                                            campo
                                                        </Badge>
                                                    </TooltipTrigger>
                                                    <TooltipContent>No oculta una página — solo un dato sensible dentro de ella.</TooltipContent>
                                                </Tooltip>
                                            )}
                                        </span>
                                    </label>
                                    <div className="pl-8 sm:pl-6">
                                        {hint && (
                                            <p id={hintId} className="text-xs text-muted-foreground">
                                                {hint}
                                            </p>
                                        )}
                                        {notice?.target === name && <NoticeText>{notice.text}</NoticeText>}
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                </div>
            )}
        </section>
    );
}

/**
 * Checkbox matrix grouped by module (collapsible, with a count and a select-all per module).
 * Checking a permission also checks everything it `requires`, and says so; a permission that
 * another checked one needs stays checked until that one goes — a role can never end up holding
 * a permission without its prerequisites, nor lose one without the user knowing. The backend
 * enforces the same again as a safety net (PermissionCatalog::expandWithDependencies()).
 */
export function PermissionMatrix({ permissionsByModule, selected, onChange, disabled }: PermissionMatrixProps) {
    const catalog = flatten(permissionsByModule);
    const [notice, setNotice] = useState<Notice | null>(null);

    /** Checks the permissions with their prerequisites. */
    const add = (target: string, names: string[]) => {
        const wanted = new Set(names.flatMap((name) => withDependencies(name, catalog)));
        const alongside = [...wanted].filter((name) => !names.includes(name) && !selected.has(name));
        onChange(new Set([...selected, ...wanted]));
        setNotice(alongside.length > 0 ? { target, text: `También se marcaron: ${labels(alongside, catalog)}.` } : null);
    };

    const toggle = (name: string, checked: boolean) => {
        if (checked) {
            add(name, [name]);
            return;
        }

        const neededBy = directDependentsOf(name, selected, catalog);
        if (neededBy.length > 0) {
            setNotice({ target: name, text: `Sigue marcado porque lo necesita: ${labels(neededBy, catalog)}. Quita eso primero.` });
            return;
        }

        onChange(new Set([...selected].filter((current) => current !== name)));
        setNotice(null);
    };

    const toggleAll = (module: string, names: string[], checked: boolean) => {
        if (checked) {
            add(module, names);
            return;
        }

        const others = [...selected].filter((name) => !names.includes(name));
        const needed = new Set(others.flatMap((name) => withDependencies(name, catalog)));
        const kept = names.filter((name) => selected.has(name) && needed.has(name));
        onChange(new Set([...others, ...kept]));
        setNotice(
            kept.length > 0 ? { target: module, text: `Siguen marcados porque otros permisos los necesitan: ${labels(kept, catalog)}.` } : null,
        );
    };

    return (
        <div className="space-y-3">
            {Object.entries(permissionsByModule).map(([module, perms]) => (
                <ModuleSection
                    key={module}
                    module={module}
                    perms={perms}
                    selected={selected}
                    catalog={catalog}
                    notice={notice}
                    disabled={disabled}
                    onToggle={toggle}
                    onToggleAll={toggleAll}
                />
            ))}
        </div>
    );
}
