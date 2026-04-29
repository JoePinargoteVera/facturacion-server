<?php

namespace App\Actions\Category;

use App\Models\Category;
use Illuminate\Database\Eloquent\Model;

class UpdateCategoryAction
{
    public function execute(Category $category, array $data): Model
    {
        $category->update([
            'name' => $data['name'] ?? $category->name,
            'active' => $data['active'] ?? $category->active,
        ]);

        return $category;
    }
}
