<?php

beforeEach(function () {
    $this->user = adminUser();
});

function sharedSidebar(?string $cookie): array
{
    $request = test()->actingAs(test()->user);
    if ($cookie !== null) {
        $request = $request->withUnencryptedCookie('sidebar_state', $cookie);
    }
    $props = $request->get(route('dashboard'))->viewData('page')['props'];

    return [$props['sidebarOpen'], $props['sidebarSaved']];
}

it('starts open and unsaved while the user has never chosen', function () {
    expect(sharedSidebar(null))->toBe([true, false]);
});

it('reports an explicit choice to open', function () {
    expect(sharedSidebar('true'))->toBe([true, true]);
});

it('reports an explicit choice to close', function () {
    expect(sharedSidebar('false'))->toBe([false, true]);
});
