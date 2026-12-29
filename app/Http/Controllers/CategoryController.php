<?php

namespace App\Http\Controllers;

use App\Http\Requests\CategoryRequest;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CategoryController extends Controller
{
    /**
     * Display a listing of the categories.
     */
    public function index(Request $request)
    {
        $query = Category::query();

        // Apply search filters
        if ($request->search) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%");
            });
        }

        // Restructure pagination data to match frontend expectations
        $categories = $query->orderBy('created_at', 'desc')
            ->paginate(10)
            ->withQueryString();

        return Inertia::render('categories/index', [
            'categories' => $categories,
            'filters' => $request->only(['search']),
        ]);
    }

    /**
     * Display trashed categories.
     */
    public function trashed(Request $request)
    {
        $query = Category::onlyTrashed();

        // Apply search filters
        if ($request->search) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%");
            });
        }

        $categories = $query->withCount(['products' => fn ($q) => $q->withTrashed()])
            ->orderBy('deleted_at', 'desc')
            ->paginate(10)
            ->withQueryString();

        return Inertia::render('categories/trashed', [
            'categories' => $categories,
            'filters' => $request->only(['search']),
        ]);
    }

    /**
     * Show the form for creating a new category.
     */
    public function create()
    {
        return Inertia::render('categories/create');
    }

    /**
     * Store a newly created category.
     */
    public function store(CategoryRequest $request)
    {
        Category::create($request->validated());

        return redirect()->route('categories.index')
            ->with('success', 'Categoría creada correctamente.');
    }

    /**
     * Display the specified category with the products filed under it.
     * The product list follows the same rules as the catalog: it needs
     * products.view and a user tied to one branch only sees that branch.
     */
    public function show(Request $request, Category $category): Response
    {
        $user = $request->user();
        $canSeeProducts = $user->can('products.view');
        $products = $category->products();

        if ($user->isRestrictedToOwnBranch()) {
            $user->branch_id ? $products->where('branch_id', $user->branch_id) : $products->whereRaw('0 = 1');
        }

        return Inertia::render('categories/show', [
            'category' => $category->only(['id', 'name', 'description', 'status', 'created_at', 'updated_at']),
            'productsCount' => $canSeeProducts ? (clone $products)->count() : null,
            'products' => $canSeeProducts
                ? $products->select(['id', 'name', 'code', 'stock', 'status', 'type', 'category_id'])
                    ->orderBy('name')
                    ->paginate(10, pageName: 'products_page')
                    ->withQueryString()
                : null,
        ]);
    }

    /**
     * Show the form for editing the specified category.
     */
    public function edit(Request $request, Category $category): Response
    {
        abort_unless($request->user()->can('categories.update'), 403, 'No tienes permisos para editar categorías.');

        return Inertia::render('categories/edit', [
            'category' => $category->only(['id', 'name', 'description', 'status']),
        ]);
    }

    /**
     * Update the specified category.
     */
    public function update(CategoryRequest $request, Category $category)
    {
        abort_unless($request->user()->can('categories.update'), 403, 'No tienes permisos para editar categorías.');

        $category->update($request->validated());

        if ($request->query('return_to') === 'show') {
            return redirect()->route('categories.show', $category)
                ->with('success', 'Categoría actualizada correctamente.');
        }

        return redirect()->route('categories.index')
            ->with('success', 'Categoría actualizada correctamente.');
    }

    /**
     * Remove the specified category (soft delete).
     */
    public function destroy(Category $category)
    {
        abort_unless(request()->user()->can('categories.delete'), 403, 'No tienes permisos para eliminar categorías.');

        $category->delete();

        return redirect()->route('categories.index')
            ->with('success', 'Categoría eliminada correctamente.');
    }

    /**
     * Restore the specified trashed category.
     */
    public function restore($id)
    {
        abort_unless(request()->user()->can('categories.restore'), 403, 'No tienes permisos para restaurar categorías.');

        $category = Category::onlyTrashed()->findOrFail($id);
        $category->restore();

        return redirect()->route('categories.trashed')
            ->with('success', 'Categoría restaurada correctamente.');
    }

    /**
     * Permanently delete the specified category from the database.
     */
    public function forceDelete($id)
    {
        // No dedicated categories.force_delete in the catalog — categories.delete
        // is the closest match, same as BranchController::forceDelete()'s precedent.
        abort_unless(request()->user()->can('categories.delete'), 403, 'No tienes permisos para eliminar categorías permanentemente.');

        $category = Category::onlyTrashed()->findOrFail($id);

        // Check if category has associated products (including soft-deleted ones)
        $productsCount = Product::withTrashed()->where('category_id', $category->id)->count();
        if ($productsCount > 0) {
            return redirect()->route('categories.trashed')
                ->with('error', "No se puede eliminar permanentemente la categoría porque tiene {$productsCount} producto(s) asociado(s), incluyendo eliminados.");
        }

        $category->forceDelete();

        return redirect()->route('categories.trashed')
            ->with('success', 'Categoría eliminada permanentemente.');
    }
}
