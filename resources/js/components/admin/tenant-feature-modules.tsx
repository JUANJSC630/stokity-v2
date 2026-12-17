import { OUTLINE_ACTION } from '@/components/admin/styles';
import { Switch } from '@/components/ui/switch';
import { formatDateTime } from '@/lib/format';
import { router } from '@inertiajs/react';
import toast from 'react-hot-toast';

export interface FeatureOption {
    key: string;
    label: string;
    enabled: boolean;
    /** False while the option is not built yet ("Próximamente"). */
    available?: boolean;
}

export interface FeatureModuleItem {
    key: string;
    label: string;
    description: string;
    enabled: boolean;
    options: FeatureOption[];
}

export interface FeatureProfileItem {
    key: string;
    label: string;
}

export interface FeatureChange {
    id: number;
    feature: string;
    enabled: boolean;
    profile: string | null;
    super_admin: string | null;
    created_at: string;
}

interface Props {
    tenantId: number;
    modules: FeatureModuleItem[];
    profiles: FeatureProfileItem[];
    changes: FeatureChange[];
}

/**
 * Super-admin switches for the optional module catalog (App\Enums\FeatureModule).
 * Each switch is one PUT; options only accept changes while their module is on,
 * but keep showing their stored value so turning the module back on is predictable.
 */
export function TenantFeatureModules({ tenantId, modules, profiles, changes }: Props) {
    // The page may be stale (another super admin switched the module off):
    // surface the server's rejection instead of failing silently.
    const visitOptions = {
        preserveScroll: true,
        onError: (errors: Record<string, string>) => toast.error(Object.values(errors)[0] ?? 'No se pudo guardar el cambio.'),
    };

    const toggle = (key: string, enabled: boolean) => router.put(`/admin/tenants/${tenantId}/features`, { key, enabled }, visitOptions);

    const labels = new Map<string, string>();
    modules.forEach((module) => {
        labels.set(module.key, module.label);
        module.options.forEach((option) => labels.set(option.key, `${module.label} · ${option.label}`));
    });

    return (
        <div className="flex flex-col gap-3">
            {profiles.length > 0 && (
                <div className="flex flex-wrap items-center gap-2">
                    {profiles.map((profile) => (
                        <button
                            key={profile.key}
                            type="button"
                            className={OUTLINE_ACTION}
                            onClick={() => router.post(`/admin/tenants/${tenantId}/features/profile`, { profile: profile.key }, visitOptions)}
                        >
                            Aplicar perfil {profile.label}
                        </button>
                    ))}
                    <p className="text-xs text-muted-foreground">Un perfil solo activa módulos; nunca apaga ni restringe nada.</p>
                </div>
            )}

            <ul className="overflow-hidden rounded-2xl border border-border/60 bg-card">
                {modules.map((module) => (
                    <li key={module.key} className="border-b border-border/40 last:border-b-0">
                        <div className="flex items-center justify-between gap-3 px-4 py-3">
                            <div className="min-w-0">
                                <label htmlFor={`feature-${module.key}`} className="text-sm font-medium">
                                    {module.label}
                                </label>
                                <p className="text-xs text-muted-foreground">{module.description}</p>
                            </div>
                            <Switch
                                id={`feature-${module.key}`}
                                checked={module.enabled}
                                onCheckedChange={(enabled) => toggle(module.key, enabled)}
                            />
                        </div>
                        {module.options.length > 0 && (
                            <ul className="flex flex-col gap-2 border-t border-border/40 bg-muted/30 px-4 py-3 pl-8">
                                {module.options.map((option) => {
                                    const available = option.available !== false;

                                    return (
                                        <li key={option.key} className="flex items-center justify-between gap-3">
                                            <label
                                                htmlFor={`feature-${option.key}`}
                                                className={`text-xs ${module.enabled && available ? 'text-foreground' : 'text-muted-foreground'}`}
                                            >
                                                {option.label}
                                                {!available && <span className="ml-1.5 text-[11px] italic">(próximamente)</span>}
                                            </label>
                                            <Switch
                                                id={`feature-${option.key}`}
                                                checked={available && option.enabled}
                                                disabled={!module.enabled || !available}
                                                onCheckedChange={(enabled) => toggle(option.key, enabled)}
                                            />
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </li>
                ))}
            </ul>

            {changes.length > 0 && (
                <div className="rounded-2xl border border-border/60 bg-card px-4 py-3">
                    <p className="mb-2 text-xs font-semibold text-muted-foreground">Últimos cambios</p>
                    <ul className="flex flex-col gap-1.5">
                        {changes.map((change) => (
                            <li key={change.id} className="text-xs text-muted-foreground">
                                <span className="text-foreground">{labels.get(change.feature) ?? change.feature}</span>{' '}
                                {change.enabled ? 'activado' : 'desactivado'}
                                {change.profile ? ' (perfil)' : ''} · {change.super_admin ?? 'Super admin eliminado'} ·{' '}
                                {formatDateTime(change.created_at)}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}
