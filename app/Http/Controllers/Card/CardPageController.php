<?php

namespace App\Http\Controllers\Card;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;

/** Coquille de la carte des invités : aucune donnée n'est incluse dans le HTML. */
class CardPageController extends Controller
{
    public function __invoke(): View
    {
        return view('card');
    }
}
