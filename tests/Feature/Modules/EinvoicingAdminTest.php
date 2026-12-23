<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\EinvoicingAccount;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FactusSimulator;

/**
 * M6 part 3: the super admin sets up the Factus account of a business — credentials, connection check, numbering
 * ranges and the range of each branch — against the simulated Factus. The business never sees any of it.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    Cache::flush();
});

afterEach(fn () => app(TenantManager::class)->forget());

/** A made-up credential, built at run time so no secret-looking literal sits in the repository. */
function fakeCredential(string $name): string
{
    return 'test-'.$name.'-'.substr(md5($name), 0, 10);
}

function einvoicingOwner(): User
{
    return User::firstOrCreate(['email' => 'owner@platform.test'], ['name' => 'Owner', 'password' => Hash::make('password123'), 'role' => User::ROLE_SUPER_ADMIN, 'status' => true, 'email_verified_at' => now()]);
}

/** @return array{tenant: Tenant, branch: Branch, admin: User} */
function einvoicingTenant(string $name = 'Farmacia Piloto', string $nit = '1113656855-7'): array
{
    $tenant = app(TenantProvisioner::class)->create([
        'business_name' => $name, 'admin_name' => "{$name} Admin", 'admin_email' => str($name)->slug().'@admin.test', 'admin_password' => 'password123',
    ]);
    $admin = User::allTenants()->where('tenant_id', $tenant->id)->where('role', 'administrador')->firstOrFail();
    app(TenantManager::class)->runAs($tenant, fn () => BusinessSetting::getSettings()->forceFill(['nit' => $nit])->save());

    return ['tenant' => $tenant, 'branch' => Branch::allTenants()->findOrFail($admin->branch_id), 'admin' => $admin];
}

function einvoicingAccountOf(Tenant $tenant): ?EinvoicingAccount
{
    return app(TenantManager::class)->runAs($tenant, fn () => EinvoicingAccount::first());
}

function saveAccount(object $test, Tenant $tenant, array $fields = [])
{
    return $test->actingAs(einvoicingOwner())->put(route('admin.tenants.einvoicing.update', $tenant), array_merge([
        'environment' => 'sandbox', 'client_id' => fakeCredential('id'), 'client_secret' => fakeCredential('secret'), 'username' => 'farmacia@piloto.test', 'password' => fakeCredential('password'),
        'is_vat_responsible' => true, 'credit_note_range_id' => 1776,
    ], $fields));
}

describe('credentials', function () {
    it('saves the account, keeps the credentials encrypted and never sends them to the page', function () {
        $world = einvoicingTenant();

        saveAccount($this, $world['tenant'])->assertSessionHas('success');

        $account = einvoicingAccountOf($world['tenant']);
        expect($account->hasCredentials())->toBeTrue()
            ->and($account->environment)->toBe('sandbox')
            ->and($account->credit_note_range_id)->toBe(1776)
            ->and($account->verified_at)->toBeNull()
            ->and(DB::table('einvoicing_accounts')->value('client_secret'))->not->toContain(fakeCredential('secret'));

        $response = $this->actingAs(einvoicingOwner())->get(route('admin.tenants.einvoicing.show', $world['tenant']));
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->where('account.has_credentials', true)
            ->where('account.environment', 'sandbox')
            ->missing('account.client_secret')->missing('account.password'));
        expect($response->getContent())->not->toContain(fakeCredential('secret'))->and($response->getContent())->not->toContain(fakeCredential('password'))->and($response->getContent())->not->toContain(fakeCredential('id'));
    });

    it('keeps the stored credentials when a field is left blank', function () {
        $world = einvoicingTenant();
        saveAccount($this, $world['tenant']);

        saveAccount($this, $world['tenant'], ['client_id' => '', 'client_secret' => '', 'username' => '', 'password' => fakeCredential('other'), 'is_vat_responsible' => false]);

        $account = einvoicingAccountOf($world['tenant']);
        expect($account->client_id)->toBe(fakeCredential('id'))->and($account->client_secret)->toBe(fakeCredential('secret'))->and($account->password)->toBe(fakeCredential('other'))
            ->and($account->is_vat_responsible)->toBeFalse();
    });

    it('asks for confirmation before going to production', function () {
        $world = einvoicingTenant();

        saveAccount($this, $world['tenant'], ['environment' => 'production'])->assertSessionHasErrors('confirm_production');
        expect(einvoicingAccountOf($world['tenant']))->toBeNull();

        saveAccount($this, $world['tenant'], ['environment' => 'production', 'confirm_production' => true])->assertSessionHasNoErrors();
        expect(einvoicingAccountOf($world['tenant'])->environment)->toBe('production');
    });

    it('forgets that the connection was verified when the way in changes', function () {
        (new FactusSimulator)->install();
        $world = einvoicingTenant();
        saveAccount($this, $world['tenant']);
        $this->actingAs(einvoicingOwner())->post(route('admin.tenants.einvoicing.test', $world['tenant']));
        expect(einvoicingAccountOf($world['tenant'])->verified_at)->not->toBeNull();

        saveAccount($this, $world['tenant'], ['client_secret' => fakeCredential('changed')]);

        expect(einvoicingAccountOf($world['tenant'])->verified_at)->toBeNull();
    });

    it('rejects an environment that does not exist', function () {
        $world = einvoicingTenant();

        saveAccount($this, $world['tenant'], ['environment' => 'staging'])->assertSessionHasErrors('environment');
    });
});

describe('IVA of the products at zero', function () {
    it('starts as excluded, lets the business choose exempt and keeps the choice when nothing is sent', function () {
        $world = einvoicingTenant();

        saveAccount($this, $world['tenant'])->assertSessionHasNoErrors();
        expect(einvoicingAccountOf($world['tenant'])->zero_rate_vat)->toBe('excluded');

        saveAccount($this, $world['tenant'], ['zero_rate_vat' => 'exempt'])->assertSessionHasNoErrors();
        expect(einvoicingAccountOf($world['tenant'])->zero_rate_vat)->toBe('exempt');

        saveAccount($this, $world['tenant'])->assertSessionHasNoErrors();
        expect(einvoicingAccountOf($world['tenant'])->zero_rate_vat)->toBe('exempt');

        $this->actingAs(einvoicingOwner())->get(route('admin.tenants.einvoicing.show', $world['tenant']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('account.zero_rate_vat', 'exempt'));
    });

    it('refuses a treatment that is not a choice for a product at 0 %', function () {
        $world = einvoicingTenant();

        saveAccount($this, $world['tenant'], ['zero_rate_vat' => 'taxed'])->assertSessionHasErrors('zero_rate_vat');
        saveAccount($this, $world['tenant'], ['zero_rate_vat' => 'cualquiera'])->assertSessionHasErrors('zero_rate_vat');
    });
});

describe('connection and ranges', function () {
    it('checks the connection, finds the company and the package that is left, and marks it verified', function () {
        (new FactusSimulator('1113656855'))->install();
        $world = einvoicingTenant();
        saveAccount($this, $world['tenant']);

        $this->actingAs(einvoicingOwner())->post(route('admin.tenants.einvoicing.test', $world['tenant']))->assertSessionHas('success', 'Conexión con Factus correcta: NIT 1113656855-7.');

        expect(einvoicingAccountOf($world['tenant'])->verified_at)->not->toBeNull();
        $this->actingAs(einvoicingOwner())->get(route('admin.tenants.einvoicing.show', $world['tenant']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('connection.company', 'FARMACIA PILOTO')
                ->where('connection.nit_matches_business', true)
                ->has('connection.packages', 1)
                ->where('connection.packages.0.available', 138)
                ->where('connection.packages.0.active', true));
    });

    it('warns when the credentials belong to another NIT', function () {
        (new FactusSimulator('1000789002'))->install();
        $world = einvoicingTenant();
        saveAccount($this, $world['tenant']);

        $this->actingAs(einvoicingOwner())->post(route('admin.tenants.einvoicing.test', $world['tenant']))->assertSessionHas('warning');

        $this->actingAs(einvoicingOwner())->get(route('admin.tenants.einvoicing.show', $world['tenant']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('connection.nit_matches_business', false));
    });

    it('explains rejected credentials and does not mark them verified', function () {
        $simulator = (new FactusSimulator)->install();
        $simulator->badCredentials = true;
        $world = einvoicingTenant();
        saveAccount($this, $world['tenant']);

        $this->actingAs(einvoicingOwner())->post(route('admin.tenants.einvoicing.test', $world['tenant']))->assertSessionHas('error');

        expect(einvoicingAccountOf($world['tenant'])->verified_at)->toBeNull();
    });

    it('does not call Factus without credentials', function () {
        $simulator = (new FactusSimulator)->install();
        $world = einvoicingTenant();

        $this->actingAs(einvoicingOwner())->post(route('admin.tenants.einvoicing.test', $world['tenant']))->assertSessionHas('error', 'Guarda primero las credenciales de Factus.');
        $this->actingAs(einvoicingOwner())->post(route('admin.tenants.einvoicing.ranges', $world['tenant']))->assertSessionHas('error');

        expect($simulator->requests)->toBeEmpty();
    });

    it('lists the invoice and credit note ranges Factus holds', function () {
        (new FactusSimulator)->install();
        $world = einvoicingTenant();
        saveAccount($this, $world['tenant']);

        $this->actingAs(einvoicingOwner())->post(route('admin.tenants.einvoicing.ranges', $world['tenant']))->assertSessionHas('success');

        $this->actingAs(einvoicingOwner())->get(route('admin.tenants.einvoicing.show', $world['tenant']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('ranges.bills.0.id', 389)->where('ranges.bills.0.prefix', 'SETP')
                ->where('ranges.credit_notes.0.id', 1776)->where('ranges.credit_notes.0.prefix', 'NC'));
    });

    it('keeps what was checked of one business apart from another', function () {
        (new FactusSimulator)->install();
        $first = einvoicingTenant('Farmacia Uno');
        $second = einvoicingTenant('Farmacia Dos', '900111222-3');
        saveAccount($this, $first['tenant']);
        $this->actingAs(einvoicingOwner())->post(route('admin.tenants.einvoicing.ranges', $first['tenant']));

        $this->actingAs(einvoicingOwner())->get(route('admin.tenants.einvoicing.show', $second['tenant']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('account', null)->where('ranges', null)->where('connection', null));
    });
});

describe('range of each branch', function () {
    it('assigns and clears the range of the branches of the business', function () {
        $world = einvoicingTenant();
        $second = app(TenantManager::class)->runAs($world['tenant'], fn () => Branch::factory()->create());

        $this->actingAs(einvoicingOwner())->put(route('admin.tenants.einvoicing.branches', $world['tenant']), ['ranges' => [$world['branch']->id => 389, $second->id => null]])->assertSessionHas('success');

        expect($world['branch']->fresh()->einvoice_numbering_range_id)->toBe(389)->and(Branch::allTenants()->find($second->id)->einvoice_numbering_range_id)->toBeNull();
    });

    it('keeps the municipality of each branch, clears it, and refuses one that does not exist', function () {
        $world = einvoicingTenant();

        $this->actingAs(einvoicingOwner())->put(route('admin.tenants.einvoicing.branches', $world['tenant']), ['ranges' => [$world['branch']->id => 389], 'municipalities' => [$world['branch']->id => '68679']])->assertSessionHas('success');
        expect($world['branch']->fresh()->municipality_code)->toBe('68679')->and($world['branch']->fresh()->einvoice_numbering_range_id)->toBe(389);

        $this->actingAs(einvoicingOwner())->put(route('admin.tenants.einvoicing.branches', $world['tenant']), ['ranges' => [$world['branch']->id => 389], 'municipalities' => [$world['branch']->id => '99999']])->assertSessionHasErrors('municipalities.'.$world['branch']->id);
        expect($world['branch']->fresh()->municipality_code)->toBe('68679');

        $this->actingAs(einvoicingOwner())->put(route('admin.tenants.einvoicing.branches', $world['tenant']), ['ranges' => [$world['branch']->id => 389], 'municipalities' => [$world['branch']->id => null]])->assertSessionHas('success');
        expect($world['branch']->fresh()->municipality_code)->toBeNull();
    });

    it('does not touch the municipality when none is sent, and refuses the branch of another business', function () {
        $world = einvoicingTenant('Farmacia Uno');
        $other = einvoicingTenant('Farmacia Dos');
        $world['branch']->forceFill(['municipality_code' => '05001'])->save();

        $this->actingAs(einvoicingOwner())->put(route('admin.tenants.einvoicing.branches', $world['tenant']), ['ranges' => [$world['branch']->id => 389]])->assertSessionHas('success');
        expect($world['branch']->fresh()->municipality_code)->toBe('05001');

        $this->actingAs(einvoicingOwner())->put(route('admin.tenants.einvoicing.branches', $world['tenant']), ['ranges' => [$world['branch']->id => 389], 'municipalities' => [$other['branch']->id => '68679']])->assertSessionHas('error');
        expect($other['branch']->fresh()->municipality_code)->toBeNull();
    });

    it('lists the municipalities for the super admin without needing a business, and for nobody else', function () {
        $world = einvoicingTenant();

        $this->actingAs(einvoicingOwner())->getJson(route('admin.einvoicing.municipalities', ['q' => 'san gil']))->assertOk()->assertJsonPath('data.0.code', '68679');
        $this->actingAs($world['admin'])->getJson(route('admin.einvoicing.municipalities', ['q' => 'san gil']))->assertForbidden();
    });

    it('refuses a branch of another business and changes nothing', function () {
        $world = einvoicingTenant('Farmacia Uno');
        $other = einvoicingTenant('Farmacia Dos');

        $this->actingAs(einvoicingOwner())->put(route('admin.tenants.einvoicing.branches', $world['tenant']), ['ranges' => [$world['branch']->id => 389, $other['branch']->id => 389]])->assertSessionHas('error');

        expect($world['branch']->fresh()->einvoice_numbering_range_id)->toBeNull()->and($other['branch']->fresh()->einvoice_numbering_range_id)->toBeNull();
    });

    it('shows the branches with their range', function () {
        $world = einvoicingTenant();
        $world['branch']->forceFill(['einvoice_numbering_range_id' => 389])->save();

        $this->actingAs(einvoicingOwner())->get(route('admin.tenants.einvoicing.show', $world['tenant']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('branches.0.range_id', 389)->where('branches.0.municipality_code', null)->has('branches.0.address')->where('business_nit', '1113656855-7'));
    });
});

describe('who can open it', function () {
    it('is for the super admin only', function () {
        $world = einvoicingTenant();

        $this->actingAs($world['admin'])->get(route('admin.tenants.einvoicing.show', $world['tenant']))->assertForbidden();
        $this->actingAs($world['admin'])->put(route('admin.tenants.einvoicing.update', $world['tenant']), ['environment' => 'sandbox', 'is_vat_responsible' => true])->assertForbidden();
        $this->actingAs($world['admin'])->post(route('admin.tenants.einvoicing.test', $world['tenant']))->assertForbidden();
    });

    it('is closed to someone who is not logged in', function () {
        $world = einvoicingTenant();

        $this->post(route('admin.tenants.einvoicing.test', $world['tenant']))->assertRedirect();
        $this->get(route('admin.tenants.einvoicing.show', $world['tenant']))->assertRedirect();
    });
});
