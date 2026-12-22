<?php

use App\Models\Client;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Einvoicing\Municipalities;
use App\Services\Einvoicing\Nit;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantProvisioner;
use Database\Seeders\PermissionSeeder;

/**
 * M6: the data the DIAN asks of a customer (kind of document, kind of person, IVA responsibility, municipality) is
 * kept on the client only for a business with the "einvoicing" module, and what is kept is checked.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    config(['feature_modules.released' => [...config('feature_modules.released'), 'einvoicing']]);
});

afterEach(fn () => app(TenantManager::class)->forget());

/** @return array{tenant: Tenant, admin: User} */
function fiscalWorld(string $name = 'Farmacia Fiscal', bool $moduleOn = true): array
{
    $tenant = app(TenantProvisioner::class)->create([
        'business_name' => $name, 'admin_name' => "{$name} Admin", 'admin_email' => str($name)->slug().'@fiscal.test', 'admin_password' => 'password123',
    ]);
    $tenant->forceFill(['features' => $moduleOn ? ['einvoicing' => true] : null])->save();

    return ['tenant' => $tenant->fresh(), 'admin' => User::allTenants()->where('tenant_id', $tenant->id)->where('role', 'administrador')->firstOrFail()];
}

function fiscalClientData(array $overrides = []): array
{
    return array_merge([
        'name' => 'Droguería Aliada SAS', 'document' => '900123456-8', 'phone' => '3001234567', 'address' => 'Calle 1 # 2-3', 'email' => 'compras@aliada.test',
        'identification_type' => '31', 'legal_organization' => '1', 'tribute_code' => '01', 'municipality_code' => '68679',
    ], $overrides);
}

function savedClient(array $world, string $document = '900123456-8'): ?Client
{
    return app(TenantManager::class)->runAs($world['tenant'], fn () => Client::where('document', $document)->first());
}

describe('keeping the fiscal data of a client', function () {
    it('saves the kind of document, the kind of person, the IVA responsibility and the municipality', function () {
        $world = fiscalWorld();

        $this->actingAs($world['admin'])->post(route('clients.store'), fiscalClientData())->assertSessionHasNoErrors();

        expect(savedClient($world)->only(['identification_type', 'legal_organization', 'tribute_code', 'municipality_code']))
            ->toBe(['identification_type' => '31', 'legal_organization' => '1', 'tribute_code' => '01', 'municipality_code' => '68679']);
    });

    it('updates them and lets them be cleared', function () {
        $world = fiscalWorld();
        $this->actingAs($world['admin'])->post(route('clients.store'), fiscalClientData());
        $client = savedClient($world);

        $this->actingAs($world['admin'])->put(route('clients.update', $client), fiscalClientData(['identification_type' => '13', 'legal_organization' => '2', 'tribute_code' => 'ZZ', 'municipality_code' => '11001', 'document' => '900123456-8']))->assertSessionHasNoErrors();
        expect($client->fresh()->only(['identification_type', 'municipality_code']))->toBe(['identification_type' => '13', 'municipality_code' => '11001']);

        $this->actingAs($world['admin'])->put(route('clients.update', $client), fiscalClientData(['identification_type' => '', 'legal_organization' => '', 'tribute_code' => '', 'municipality_code' => '']))->assertSessionHasNoErrors();
        expect($client->fresh()->only(['identification_type', 'legal_organization', 'tribute_code', 'municipality_code']))->each->toBeNull();
    });

    it('drops them silently for a business without the module, saving the rest as always', function () {
        $world = fiscalWorld('Sin Modulo', moduleOn: false);

        $this->actingAs($world['admin'])->post(route('clients.store'), fiscalClientData(['identification_type' => 'XX', 'municipality_code' => '99999']))->assertSessionHasNoErrors();

        $client = savedClient($world);
        expect($client)->not->toBeNull()
            ->and($client->name)->toBe('Droguería Aliada SAS')
            ->and($client->only(['identification_type', 'legal_organization', 'tribute_code', 'municipality_code']))->each->toBeNull();
    });

    it('refuses values that are not on the lists', function (string $field, string $value) {
        $world = fiscalWorld();

        $this->actingAs($world['admin'])->post(route('clients.store'), fiscalClientData([$field => $value]))->assertSessionHasErrors($field);

        expect(savedClient($world))->toBeNull();
    })->with([
        'kind of document' => ['identification_type', '99'],
        'kind of person' => ['legal_organization', '3'],
        'IVA responsibility' => ['tribute_code', '02'],
        'municipality that does not exist' => ['municipality_code', '99999'],
        'municipality of another format' => ['municipality_code', 'San Gil'],
    ]);

    it('checks the check digit of a NIT written with one', function () {
        $world = fiscalWorld();

        $this->actingAs($world['admin'])->post(route('clients.store'), fiscalClientData(['document' => '900123456-1']))->assertSessionHasErrors(['document' => 'El dígito de verificación del NIT no es correcto.']);
        expect(savedClient($world, '900123456-1'))->toBeNull();

        $this->actingAs($world['admin'])->post(route('clients.store'), fiscalClientData(['document' => '900123456-8']))->assertSessionHasNoErrors();
        $this->actingAs($world['admin'])->post(route('clients.store'), fiscalClientData(['document' => '900777888', 'email' => 'otra@aliada.test']))->assertSessionHasNoErrors();
        $this->actingAs($world['admin'])->post(route('clients.store'), fiscalClientData(['document' => '1020304-5', 'identification_type' => '13', 'email' => 'tercera@aliada.test']))->assertSessionHasNoErrors();

        expect(savedClient($world, '900123456-8'))->not->toBeNull()->and(savedClient($world, '900777888'))->not->toBeNull()->and(savedClient($world, '1020304-5'))->not->toBeNull();
    });

    it('checks the check digit also when the type was left empty and the document is written as a NIT', function () {
        $world = fiscalWorld();

        $this->actingAs($world['admin'])->post(route('clients.store'), fiscalClientData(['document' => '900123456-9', 'identification_type' => '']))->assertSessionHasErrors('document');
        $this->actingAs($world['admin'])->post(route('clients.store'), fiscalClientData(['document' => '900123456-8', 'identification_type' => '', 'email' => 'b@aliada.test']))->assertSessionHasNoErrors();
        $this->actingAs($world['admin'])->post(route('clients.store'), fiscalClientData(['document' => '1020304-5', 'identification_type' => '13', 'email' => 'c@aliada.test']))->assertSessionHasNoErrors();

        expect(savedClient($world, '900123456-9'))->toBeNull()->and(savedClient($world, '900123456-8'))->not->toBeNull();
    });

    it('does not touch the clients of another business', function () {
        $first = fiscalWorld('Farmacia Uno');
        $second = fiscalWorld('Farmacia Dos');
        $this->actingAs($first['admin'])->post(route('clients.store'), fiscalClientData());

        $this->actingAs($second['admin'])->post(route('clients.store'), fiscalClientData(['municipality_code' => '05001']))->assertSessionHasNoErrors();

        expect(savedClient($first)->municipality_code)->toBe('68679')->and(savedClient($second)->municipality_code)->toBe('05001');
    });
});

describe('municipality search', function () {
    it('finds by name without caring about case or accents, and shows the department', function () {
        $world = fiscalWorld();

        $response = $this->actingAs($world['admin'])->getJson(route('einvoicing.municipalities', ['q' => 'bogota']));

        $response->assertOk()->assertJsonPath('data.0', ['code' => '11001', 'name' => 'BOGOTÁ, D.C.', 'department' => 'BOGOTÁ, D.C.']);
    });

    it('puts the names that start with what was typed before those that only contain it', function () {
        $world = fiscalWorld();

        $codes = collect($this->actingAs($world['admin'])->getJson(route('einvoicing.municipalities', ['q' => 'san gil']))->json('data'))->pluck('code');

        expect($codes->first())->toBe('68679');
    });

    it('finds by department and by code, and never returns more than fifteen', function () {
        $world = fiscalWorld();

        $byDepartment = $this->actingAs($world['admin'])->getJson(route('einvoicing.municipalities', ['q' => 'santander']))->json('data');
        $byCode = $this->actingAs($world['admin'])->getJson(route('einvoicing.municipalities', ['q' => '68679']))->json('data');

        expect($byDepartment)->toHaveCount(15)->and($byCode[0]['name'])->toBe('SAN GIL');
    });

    it('answers nothing to an empty search and gives the name of a known code', function () {
        $world = fiscalWorld();

        $this->actingAs($world['admin'])->getJson(route('einvoicing.municipalities', ['q' => '  ']))->assertOk()->assertJsonPath('data', []);
        $this->actingAs($world['admin'])->getJson(route('einvoicing.municipalities', ['code' => '68679']))->assertJsonPath('data.0.name', 'SAN GIL');
        $this->actingAs($world['admin'])->getJson(route('einvoicing.municipalities', ['code' => '00000']))->assertJsonPath('data', []);
        $this->actingAs($world['admin'])->getJson(route('einvoicing.municipalities', ['code' => '1']))->assertJsonValidationErrors('code');
    });

    it('is closed to a business without the module and to someone not logged in', function () {
        $off = fiscalWorld('Sin Modulo', moduleOn: false);

        $this->actingAs($off['admin'])->getJson(route('einvoicing.municipalities', ['q' => 'bogota']))->assertNotFound();
        auth()->logout();
        $this->getJson(route('einvoicing.municipalities', ['q' => 'bogota']))->assertUnauthorized();
    });
});

describe('the lists', function () {
    it('has the municipalities of Colombia, once each, with a DANE code of five digits', function () {
        $all = Municipalities::all();
        $codes = array_column($all, 'code');

        expect(count($all))->toBeGreaterThan(1100)
            ->and($codes)->toBe(array_values(array_unique($codes)))
            ->and(collect($codes)->every(fn ($code) => preg_match('/^\d{5}$/', $code) === 1))->toBeTrue()
            ->and(Municipalities::find('68679'))->toBe(['code' => '68679', 'name' => 'SAN GIL', 'department' => 'SANTANDER'])
            ->and(Municipalities::find('05001')['name'])->toBe('MEDELLÍN')
            ->and(Municipalities::exists('76001'))->toBeTrue()
            ->and(Municipalities::exists('99999'))->toBeFalse();
    });

    it('calculates the check digit of a NIT as the DIAN does', function (string $digits, int $dv) {
        expect(Nit::checkDigit($digits))->toBe($dv);
    })->with([
        'the DIAN itself' => ['800197268', 4],
        'the pharmacy' => ['1113656855', 7],
        'a company' => ['900123456', 8],
    ]);

    it('tells a NIT written with its check digit from a cédula and from noise', function () {
        expect(Nit::looksLikeNit('900123456-8'))->toBeTrue()
            ->and(Nit::looksLikeNit('900.123.456-8'))->toBeTrue()
            ->and(Nit::looksLikeNit('1020304050'))->toBeFalse()
            ->and(Nit::looksLikeNit('......-9'))->toBeFalse()
            ->and(Nit::looksLikeNit('abc-1'))->toBeFalse();
    });

    it('reads a NIT written in the usual ways and refuses what is not one', function () {
        expect(Nit::parse('900.123.456-8'))->toBe(['digits' => '900123456', 'dv' => '8'])
            ->and(Nit::parse('900123456'))->toBe(['digits' => '900123456', 'dv' => null])
            ->and(Nit::parse('Pedro'))->toBeNull()
            ->and(Nit::parse('12345'))->toBeNull()
            ->and(Nit::hasValidCheckDigit('900123456-8'))->toBeTrue()
            ->and(Nit::hasValidCheckDigit('900123456-9'))->toBeFalse()
            ->and(Nit::hasValidCheckDigit('900123456'))->toBeTrue()
            ->and(Nit::hasValidCheckDigit('no es un nit'))->toBeTrue();
    });
});
