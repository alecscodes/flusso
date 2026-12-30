<?php

namespace App\Mcp\Tools;

use App\Enums\CategoryType;
use App\Http\Requests\CategoryRequest;
use App\Services\CategoryService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('create_category')]
#[Description('Create a category. Only do this when no existing category (list_categories) fits.')]
#[IsDestructive(false)]
class CreateCategory extends FlussoTool
{
    /**
     * Create a new create category instance.
     */
    public function __construct(private CategoryService $categories) {}

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $data = $request->validate((new CategoryRequest)->rules());

        return Response::json($this->category($this->categories->createCategory($this->user($request), $data)));
    }

    /**
     * Get the tool's input schema.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required(),
            'type' => $schema->string()->enum(CategoryType::class)->required(),
            'icon' => $schema->string()->description('Optional icon name.'),
            'color' => $schema->string()->description('Optional hex color like #7C3AED.'),
        ];
    }
}
