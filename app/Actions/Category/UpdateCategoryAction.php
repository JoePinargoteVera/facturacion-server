<?php

namespace App\Actions\Category;

use App\Models\Category;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class UpdateCategoryAction
{
    public function execute(Category $category, array $data): Model
    {
        return DB::transaction(function () use ($category, $data) {
            $category->update([
                'name' => $this->value($data, 'name', $category->name),
                'description' => $this->value($data, 'description', $category->description),
                'active' => $this->value($data, 'active', $category->active),
            ]);

            return $category;
        });
    }

    private function value(array $data, string $key, mixed $fallback): mixed
    {
        return array_key_exists($key, $data) ? $data[$key] : $fallback;
    }
}
