<?php

namespace App\Http\Controllers;

use App\Services\Einvoicing\Municipalities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MunicipalityController extends Controller
{
    /**
     * Municipalities matching what was typed ("q"), or the one with a given DANE "code" to show its name.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['q' => ['nullable', 'string', 'max:60'], 'code' => ['nullable', 'string', 'size:5']]);

        if ($request->filled('code')) {
            $found = Municipalities::find((string) $request->query('code'));

            return response()->json(['data' => $found === null ? [] : [$found]]);
        }

        return response()->json(['data' => Municipalities::search((string) $request->query('q', ''))]);
    }
}
