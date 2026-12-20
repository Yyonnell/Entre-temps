<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;

class AdminPageController extends Controller
{
    public function __invoke(): View
    {
        return view('gestion.app');
    }
}
