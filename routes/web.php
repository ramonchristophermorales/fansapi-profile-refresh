<?php

use App\Models\Profile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function (Request $request) {
    $term = $request->string('q')->limit(64, '')->toString();

    return view('profiles', [
        'term' => $term,
        'profiles' => $term === ''
            ? Profile::orderBy('username')->limit(50)->get()
            : Profile::search($term)->take(50)->get(),
    ]);
});
