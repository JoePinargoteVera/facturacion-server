<?php

namespace App\Actions\Category;

use App\Models\Category;
use Illuminate\Database\Eloquent\Model;

class CreateCategoryAction
{
    public function execute(array $data): Model
    {
        return Category::create([
            'name' => $data['name'],
            'active' => $data['active'] ?? true,
        ]);
    }
}
