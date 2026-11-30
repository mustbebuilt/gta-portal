<?php

namespace App\Http\Controllers;

use App\Support\PortalHome120;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PortalHomeController extends Controller
{
    public function index(Request $request): Response
    {
        return response()
            ->view('home.index', ['home' => PortalHome120::build($request->user(), $request)])
            ->header('Cache-Control', 'no-store, private');
    }
}
