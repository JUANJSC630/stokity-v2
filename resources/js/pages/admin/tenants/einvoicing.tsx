import { Field } from '@/components/admin/field';
import { BACK_BUTTON, OUTLINE_ACTION, PILL, PRIMARY_BUTTON } from '@/components/admin/styles';
import { MunicipalityField } from '@/components/clients/fiscal-data-fields';
import AppLayout from '@/layouts/app-layout';
import { formatDateTime } from '@/lib/format';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { ChevronLeft, FileCheck2, PlugZap, RefreshCw } from 'lucide-react';
import { useState, type ReactNode } from 'react';

interface Range {
    id: number;
    prefix: string;
    from: number | null;
    to: number | null;
    current: number | null;
    end_date: string | null;
    expired: boolean;
}

interface Props {
    tenant: { id: number; name: string; module_enabled: boolean };
    account: {
        environment: 'sandbox' | 'production';
        mode: 'on_request' | 'automatic';
        zero_rate_vat: 'excluded' | 'exempt';
        automatic_since: string | null;
        is_vat_responsible: boolean;
        credit_note_range_id: number | null;
        has_credentials: boolean;
        verified_at: string | null;
    } | null;
    business_nit: string | null;
    branches: {
        id: number;
        name: string;
        range_id: number | null;
        municipality_code: string | null;
        address: string | null;
        phone: string | null;
        email: string | null;
    }[];
    ranges: { bills: Range[]; credit_notes: Range[]; synced_at: string } | null;
    connection: {
        company: string;
        nit: string;
        dv: string;
        nit_matches_business: boolean;
        packages: { name: string; available: number | null; unlimited: boolean; expires_at: string | null; active: boolean }[];
        checked_at: string;
    } | null;
    documents: { validated: number; pending: number; rejected: number };
}

const SELECT =
    'h-11 w-full rounded-lg border border-border/60 bg-background px-3 text-base focus:ring-2 focus:ring-[var(--brand-primary)] focus:outline-none sm:h-9 sm:text-sm';

function Card({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="flex flex-col gap-3 rounded-2xl border border-border/60 bg-card p-4">
            <h2 className="text-sm font-semibold">{title}</h2>
            {children}
        </section>
    );
}

const describeRange = (range: Range) => `${range.prefix} · ${range.current ?? range.from} de ${range.to}${range.expired ? ' (vencido)' : ''}`;

export default function TenantEinvoicing({ tenant, account, business_nit, branches, ranges, connection, documents }: Props) {
    const base = `/admin/tenants/${tenant.id}/einvoicing`;
    const form = useForm({
        environment: account?.environment ?? 'sandbox',
        confirm_production: false as boolean,
        mode: account?.mode ?? 'on_request',
        confirm_automatic: false as boolean,
        client_id: '',
        client_secret: '',
        username: '',
        password: '',
        is_vat_responsible: account?.is_vat_responsible ?? true,
        zero_rate_vat: account?.zero_rate_vat ?? 'excluded',
        credit_note_range_id: account?.credit_note_range_id ? String(account.credit_note_range_id) : '',
    });
    const [branchRanges, setBranchRanges] = useState<Record<number, string>>(
        Object.fromEntries(branches.map((branch) => [branch.id, branch.range_id ? String(branch.range_id) : ''])),
    );
    const [branchMunicipalities, setBranchMunicipalities] = useState<Record<number, string>>(
        Object.fromEntries(branches.map((branch) => [branch.id, branch.municipality_code ?? ''])),
    );
    const [busy, setBusy] = useState<string | null>(null);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Negocios', href: '/admin/tenants' },
        { title: tenant.name, href: `/admin/tenants/${tenant.id}` },
        { title: 'Facturación electrónica', href: base },
    ];

    const post = (what: string, url: string) =>
        router.post(url, {}, { preserveScroll: true, onStart: () => setBusy(what), onFinish: () => setBusy(null) });
    const saveBranches = () =>
        router.put(
            `${base}/branches`,
            {
                ranges: Object.fromEntries(Object.entries(branchRanges).map(([id, value]) => [id, value === '' ? null : Number(value)])),
                municipalities: Object.fromEntries(Object.entries(branchMunicipalities).map(([id, value]) => [id, value === '' ? null : value])),
            },
            { preserveScroll: true },
        );

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({ ...data, credit_note_range_id: data.credit_note_range_id === '' ? null : Number(data.credit_note_range_id) }));
        form.put(base, {
            preserveScroll: true,
            onSuccess: () => form.reset('client_id', 'client_secret', 'username', 'password', 'confirm_production'),
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`Facturación electrónica · ${tenant.name}`} />
            <div className="flex flex-col gap-5 p-4 sm:p-6">
                <div className="flex items-start gap-3">
                    <Link href={`/admin/tenants/${tenant.id}`} aria-label="Volver al negocio" className={BACK_BUTTON}>
                        <ChevronLeft className="h-4 w-4" />
                    </Link>
                    <div className="min-w-0 flex-1">
                        <h1 className="flex flex-wrap items-center gap-2 text-xl font-bold">
                            <FileCheck2 className="h-5 w-5" aria-hidden="true" />
                            Facturación electrónica
                        </h1>
                        <p className="text-xs break-words text-muted-foreground">
                            {tenant.name} · NIT {business_nit ?? 'sin registrar'}
                        </p>
                        <div className="mt-2 flex flex-wrap gap-2">
                            <span className={PILL}>{tenant.module_enabled ? 'Módulo activo' : 'Módulo apagado para este negocio'}</span>
                            <span className={PILL}>{documents.validated} validados</span>
                            <span className={PILL}>{documents.pending} pendientes</span>
                            <span className={PILL}>{documents.rejected} rechazados</span>
                        </div>
                    </div>
                </div>

                <Card title="Cuenta de Factus">
                    <form onSubmit={submit} className="flex flex-col gap-3">
                        <p className="text-xs text-muted-foreground">
                            Las credenciales no se muestran nunca.{' '}
                            {account?.has_credentials
                                ? 'Ya hay credenciales guardadas: deja en blanco lo que no cambie.'
                                : 'Aún no hay credenciales guardadas.'}
                        </p>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Field
                                id="client_id"
                                label="Client ID"
                                autoComplete="off"
                                value={form.data.client_id}
                                onChange={(e) => form.setData('client_id', e.target.value)}
                                error={form.errors.client_id}
                            />
                            <Field
                                id="client_secret"
                                label="Client secret"
                                type="password"
                                autoComplete="new-password"
                                value={form.data.client_secret}
                                onChange={(e) => form.setData('client_secret', e.target.value)}
                                error={form.errors.client_secret}
                            />
                            <Field
                                id="username"
                                label="Usuario"
                                autoComplete="off"
                                value={form.data.username}
                                onChange={(e) => form.setData('username', e.target.value)}
                                error={form.errors.username}
                            />
                            <Field
                                id="password"
                                label="Contraseña"
                                type="password"
                                autoComplete="new-password"
                                value={form.data.password}
                                onChange={(e) => form.setData('password', e.target.value)}
                                error={form.errors.password}
                            />
                        </div>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="space-y-1.5">
                                <label htmlFor="environment" className="text-xs font-medium">
                                    Ambiente
                                </label>
                                <select
                                    id="environment"
                                    className={SELECT}
                                    value={form.data.environment}
                                    onChange={(e) => form.setData('environment', e.target.value as 'sandbox' | 'production')}
                                >
                                    <option value="sandbox">Sandbox (pruebas)</option>
                                    <option value="production">Producción (facturas reales)</option>
                                </select>
                            </div>
                            <Field
                                id="credit_note_range_id"
                                label="Rango de notas crédito (id de Factus)"
                                inputMode="numeric"
                                value={form.data.credit_note_range_id}
                                onChange={(e) => form.setData('credit_note_range_id', e.target.value)}
                                error={form.errors.credit_note_range_id}
                            />
                        </div>
                        <label className="flex items-center gap-2 text-sm">
                            <input
                                type="checkbox"
                                checked={form.data.is_vat_responsible}
                                onChange={(e) => form.setData('is_vat_responsible', e.target.checked)}
                            />
                            El negocio es responsable de IVA
                        </label>
                        {form.data.is_vat_responsible ? (
                            <div className="space-y-1.5">
                                <label htmlFor="zero_rate_vat" className="text-xs font-medium">
                                    Los productos con IVA 0 se facturan como
                                </label>
                                <select
                                    id="zero_rate_vat"
                                    className={SELECT}
                                    value={form.data.zero_rate_vat}
                                    onChange={(e) => form.setData('zero_rate_vat', e.target.value as 'excluded' | 'exempt')}
                                >
                                    <option value="excluded">Excluidos de IVA (lo más común en una tienda)</option>
                                    <option value="exempt">Exentos de IVA (tarifa 0 %)</option>
                                </select>
                                <p className="text-xs text-muted-foreground">
                                    Cada producto puede decidir distinto desde su formulario. Un negocio no responsable de IVA factura todo como
                                    excluido.
                                </p>
                            </div>
                        ) : (
                            <p className="rounded-lg bg-muted/50 p-3 text-xs text-muted-foreground">
                                Negocio no responsable de IVA: todos los productos se facturan como excluidos.
                            </p>
                        )}
                        <div className="space-y-1.5">
                            <label htmlFor="mode" className="text-xs font-medium">
                                Cómo se factura
                            </label>
                            <select
                                id="mode"
                                className={SELECT}
                                value={form.data.mode}
                                onChange={(e) => form.setData('mode', e.target.value as 'on_request' | 'automatic')}
                            >
                                <option value="on_request">A pedido (el botón «Emitir factura electrónica» de cada venta)</option>
                                <option value="automatic">Automático (cada venta nueva se factura sola, unos minutos después)</option>
                            </select>
                            {account?.mode === 'automatic' && account.automatic_since && (
                                <p className="text-xs text-muted-foreground">
                                    Automático desde el {formatDateTime(account.automatic_since)}: las ventas anteriores no se facturan solas.
                                </p>
                            )}
                        </div>
                        {form.data.mode === 'automatic' && account?.mode !== 'automatic' && (
                            <label className="flex items-start gap-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200">
                                <input
                                    type="checkbox"
                                    className="mt-0.5"
                                    checked={form.data.confirm_automatic}
                                    onChange={(e) => form.setData('confirm_automatic', e.target.checked)}
                                />
                                <span>
                                    Confirmo que desde ahora se factura sola cada venta nueva a consumidor final o al cliente de la venta, y que el
                                    contador ya confirmó que el negocio debe facturar todas sus ventas.
                                    {form.errors.confirm_automatic && (
                                        <span className="mt-1 block text-xs text-red-600">{form.errors.confirm_automatic}</span>
                                    )}
                                </span>
                            </label>
                        )}
                        {form.data.environment === 'production' && (
                            <label className="flex items-start gap-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200">
                                <input
                                    type="checkbox"
                                    className="mt-0.5"
                                    checked={form.data.confirm_production}
                                    onChange={(e) => form.setData('confirm_production', e.target.checked)}
                                />
                                <span>
                                    Confirmo que en producción cada factura es un documento fiscal real ante la DIAN y que el negocio ya está
                                    habilitado.
                                    {form.errors.confirm_production && (
                                        <span className="mt-1 block text-xs text-red-600">{form.errors.confirm_production}</span>
                                    )}
                                </span>
                            </label>
                        )}
                        <div className="flex flex-wrap gap-2">
                            <button type="submit" disabled={form.processing} className={PRIMARY_BUTTON}>
                                Guardar
                            </button>
                            <button
                                type="button"
                                disabled={!account?.has_credentials || busy === 'test'}
                                onClick={() => post('test', `${base}/test`)}
                                className={OUTLINE_ACTION}
                            >
                                <PlugZap className="h-4 w-4 sm:h-3.5 sm:w-3.5" aria-hidden="true" />
                                Probar conexión
                            </button>
                        </div>
                        {account?.verified_at && (
                            <p className="text-xs text-muted-foreground">Verificada el {formatDateTime(account.verified_at)}.</p>
                        )}
                    </form>
                </Card>

                {connection && (
                    <Card title="Conexión">
                        <p className="text-sm">
                            {connection.company} · NIT {connection.nit}-{connection.dv}
                        </p>
                        {!connection.nit_matches_business && (
                            <p className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200">
                                El NIT de Factus no coincide con el del negocio ({business_nit ?? 'sin registrar'}). Revisa que sean las credenciales
                                de este negocio.
                            </p>
                        )}
                        <ul className="flex flex-col gap-1 text-sm">
                            {connection.packages.map((pack) => (
                                <li key={pack.name}>
                                    {pack.name}: {pack.unlimited ? 'ilimitado' : `${pack.available ?? '—'} documentos disponibles`}
                                    {pack.expires_at && ` · vence ${formatDateTime(pack.expires_at)}`}
                                    {!pack.active && ' · inactivo o vencido'}
                                </li>
                            ))}
                            {connection.packages.length === 0 && (
                                <li className="text-muted-foreground">Factus no devolvió un paquete de facturación.</li>
                            )}
                        </ul>
                    </Card>
                )}

                <Card title="Rangos de numeración">
                    <div className="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            disabled={!account?.has_credentials || busy === 'ranges'}
                            onClick={() => post('ranges', `${base}/ranges`)}
                            className={OUTLINE_ACTION}
                        >
                            <RefreshCw className="h-4 w-4 sm:h-3.5 sm:w-3.5" aria-hidden="true" />
                            Sincronizar con Factus
                        </button>
                        {ranges && <span className="text-xs text-muted-foreground">Última lectura: {formatDateTime(ranges.synced_at)}</span>}
                    </div>
                    {ranges ? (
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div>
                                <h3 className="text-xs font-medium">Facturas</h3>
                                <ul className="text-sm">
                                    {ranges.bills.map((range) => (
                                        <li key={range.id}>
                                            #{range.id} · {describeRange(range)}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                            <div>
                                <h3 className="text-xs font-medium">Notas crédito</h3>
                                <ul className="text-sm">
                                    {ranges.credit_notes.map((range) => (
                                        <li key={range.id}>
                                            #{range.id} · {describeRange(range)}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        </div>
                    ) : (
                        <p className="text-xs text-muted-foreground">Sincroniza para ver los rangos activos del NIT.</p>
                    )}
                </Card>

                <Card title="Rango de facturas por sede">
                    <div className="flex flex-col gap-3">
                        {branches.map((branch) => (
                            <div key={branch.id} className="grid items-center gap-2 sm:grid-cols-2">
                                <label htmlFor={`branch-${branch.id}`} className="text-sm font-medium">
                                    {branch.name}
                                </label>
                                <select
                                    id={`branch-${branch.id}`}
                                    className={SELECT}
                                    value={branchRanges[branch.id] ?? ''}
                                    onChange={(e) => setBranchRanges({ ...branchRanges, [branch.id]: e.target.value })}
                                >
                                    <option value="">Sin rango (no factura)</option>
                                    {ranges?.bills.map((range) => (
                                        <option key={range.id} value={range.id}>
                                            {describeRange(range)} (#{range.id})
                                        </option>
                                    ))}
                                    {branchRanges[branch.id] && !ranges?.bills.some((range) => String(range.id) === branchRanges[branch.id]) && (
                                        <option value={branchRanges[branch.id]}>Rango #{branchRanges[branch.id]}</option>
                                    )}
                                </select>
                                <div className="flex flex-col gap-1 sm:col-span-2">
                                    <MunicipalityField
                                        label={`Municipio de ${branch.name} (sede que emite)`}
                                        routeName="admin.einvoicing.municipalities"
                                        value={branchMunicipalities[branch.id] ?? ''}
                                        onChange={(code) => setBranchMunicipalities({ ...branchMunicipalities, [branch.id]: code })}
                                    />
                                    <p className="text-xs text-muted-foreground">
                                        {branch.address
                                            ? `La factura saldrá con: ${branch.name} · ${branch.address}${branch.phone ? ` · ${branch.phone}` : ''}${branch.email ? ` · ${branch.email}` : ''}.`
                                            : 'La sede no tiene dirección (se pone en Sucursales): la factura saldrá con la dirección registrada del NIT.'}
                                        {branch.address && !branchMunicipalities[branch.id] && ' Sin municipio, también saldrá con la del NIT.'}
                                    </p>
                                </div>
                            </div>
                        ))}
                        <button type="button" onClick={saveBranches} className={`${PRIMARY_BUTTON} self-start`}>
                            Guardar rangos por sede
                        </button>
                    </div>
                </Card>
            </div>
        </AppLayout>
    );
}
