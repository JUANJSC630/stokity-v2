<?php

use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\PaymentMethod;
use App\Models\Product;

beforeEach(function () {
    $this->branch = Branch::factory()->create();
    $this->category = Category::factory()->create();
    $this->user = vendedorUser($this->branch);

    BusinessSetting::factory()->create();
    PaymentMethod::factory()->create(['code' => 'cash']);

    Product::factory()->create([
        'branch_id' => $this->branch->id,
        'category_id' => $this->category->id,
        'name' => 'Café Premium',
        'code' => 'CAFE100',
        'status' => true,
    ]);
});

describe('Product Search', function () {
    it('returns matches by name', function () {
        $response = $this->actingAs($this->user)
            ->getJson(route('api.products.search', ['q' => 'Café']));

        $response->assertOk();
        $response->assertJsonFragment(['name' => 'Café Premium']);
    });

    it('returns matches by code', function () {
        $response = $this->actingAs($this->user)
            ->getJson(route('api.products.search', ['q' => 'CAFE100']));

        $response->assertOk();
        $response->assertJsonFragment(['code' => 'CAFE100']);
    });

    it('only returns products from user branch', function () {
        $otherBranch = Branch::factory()->create();
        Product::factory()->create([
            'branch_id' => $otherBranch->id,
            'category_id' => $this->category->id,
            'name' => 'Café Remoto',
            'code' => 'CAFE200',
            'status' => true,
        ]);

        $response = $this->actingAs($this->user)
            ->getJson(route('api.products.search', ['q' => 'Café']));

        $response->assertJsonFragment(['name' => 'Café Premium']);
        $response->assertJsonMissing(['name' => 'Café Remoto']);
    });

    it('only returns active products', function () {
        Product::factory()->create([
            'branch_id' => $this->branch->id,
            'category_id' => $this->category->id,
            'name' => 'Café Inactivo',
            'code' => 'CAFE300',
            'status' => false,
        ]);

        $response = $this->actingAs($this->user)
            ->getJson(route('api.products.search', ['q' => 'Café']));

        $response->assertJsonMissing(['name' => 'Café Inactivo']);
    });

    it('finds every word in any order, with or without accents, in the name or the code', function (string $query, array $expected) {
        foreach (['COLG75' => 'Colgate Triple Acción 75 ml', 'COLG100' => 'Colgate Total 100 ml', 'ACE500' => 'Acetaminofén Genfar 500 mg', 'GASA75' => 'Gasa estéril 7,5 x 7,5'] as $code => $name) {
            Product::factory()->create([
                'branch_id' => $this->branch->id, 'category_id' => $this->category->id, 'name' => $name, 'code' => $code, 'status' => true,
            ]);
        }

        $codes = collect($this->actingAs($this->user)->getJson(route('api.products.search', ['q' => $query]))->assertOk()->json())->pluck('code')->sort()->values()->all();

        expect($codes)->toBe($expected);
    })->with([
        'brand and size' => ['colgate 75', ['COLG75']],
        'any order' => ['75 colgate', ['COLG75']],
        'part of a word' => ['acetamin 500', ['ACE500']],
        'without the accent' => ['ACETAMINOFEN', ['ACE500']],
        'with an accent the name lacks' => ['cólgate tótal', ['COLG100']],
        'name and code' => ['gasa GASA75', ['GASA75']],
        'extra spaces' => ['  colgate   ml ', ['COLG100', 'COLG75']],
        'one word that matches nothing' => ['colgate 900', []],
    ]);

    it('puts the exact code first even when other names contain it', function () {
        foreach (['A 7701' => 'X1', 'Zeta' => '7701'] as $name => $code) {
            Product::factory()->create(['branch_id' => $this->branch->id, 'category_id' => $this->category->id, 'name' => $name, 'code' => $code, 'status' => true]);
        }

        expect($this->actingAs($this->user)->getJson(route('api.products.search', ['q' => '7701']))->json('0.code'))->toBe('7701');
    });

    it('returns the given products by id, all of them, and never one of another branch', function () {
        $own = Product::factory()->count(55)->create(['branch_id' => $this->branch->id, 'category_id' => $this->category->id, 'status' => true])->modelKeys();
        $other = Product::factory()->create(['branch_id' => Branch::factory()->create()->id, 'category_id' => $this->category->id, 'status' => true]);

        $ids = collect($this->actingAs($this->user)->getJson(route('api.products.search', ['ids' => [...$own, $other->id]]))->assertOk()->json())->pluck('id');

        expect($ids->sort()->values()->all())->toBe($own);
    });

    it('rate limit header is present', function () {
        $response = $this->actingAs($this->user)
            ->getJson(route('api.products.search', ['q' => 'test']));

        $response->assertHeader('X-RateLimit-Limit');
    });
});
