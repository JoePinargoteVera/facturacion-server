<?php

namespace App\Actions\Category;

use App\Models\Category;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CreateCategoryAction
{
    public function execute(array $data): Model
    {
        return DB::transaction(function () use ($data) {

            $category = Category::create([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'company_id' => $data['company_id'],
                'active' => $data['active'] ?? true,
            ]);

            return $category;
        });
    }
}
