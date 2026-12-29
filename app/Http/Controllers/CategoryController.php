<?php

namespace App\Http\Controllers;

use App\Http\Requests\CategoryRequest;
use App\Models\Category;
use App\Services\CategoryService;
use App\Support\FlashToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CategoryController extends Controller
{
    /**
     * Create a new category controller instance.
     */
    public function __construct(
        private CategoryService $categoryService
    ) {}

    /**
     * Show the categories.
     */
    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Category::class);

        return Inertia::render('Categories/Index', [
            'categories' => $this->categoryService->getCategoriesForUser($request->user()),
        ]);
    }

    /**
     * Create a new category.
     */
    public function store(CategoryRequest $request): RedirectResponse
    {
        $this->categoryService->createCategory($request->user(), $request->validated());

        FlashToast::success('Category created.');

        return redirect()->route('categories.index');
    }

    /**
     * Show a category.
     */
    public function show(Category $category): Response
    {
        $this->authorize('view', $category);

        return Inertia::render('Categories/Show', [
            'category' => $category,
        ]);
    }

    /**
     * Change a category.
     */
    public function update(CategoryRequest $request, Category $category): RedirectResponse
    {
        $this->categoryService->updateCategory($category, $request->validated());

        FlashToast::success('Category updated.');

        return redirect()->route('categories.index');
    }

    /**
     * Delete a category; its transactions keep it.
     */
    public function destroy(Category $category): RedirectResponse
    {
        $this->authorize('delete', $category);

        $category->delete();

        FlashToast::success('Category deleted.');

        return redirect()->route('categories.index');
    }
}
