<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/desktop/{path?}', function () {
    $index = public_path('desktop/index.html');
    abort_unless(is_file($index), 404);

    return response()->file($index);
})->where('path', '.*');
