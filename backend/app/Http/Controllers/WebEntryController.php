<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PublicUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class WebEntryController extends Controller
{
    /**
     * @return array{message: string}
     */
    public function index(): array
    {
        return ['message' => config('app.name', 'API').' API'];
    }

    public function clientRegister(Request $request): RedirectResponse
    {
        $frontendUrl = PublicUrl::website();
        $currentRoot = rtrim($request->getSchemeAndHttpHost(), '/');

        if ($frontendUrl === '' || $frontendUrl === $currentRoot) {
            abort(404);
        }

        $queryString = $request->getQueryString();
        $target = PublicUrl::website('/client/register');

        if ($queryString) {
            $target .= '?'.$queryString;
        }

        return redirect()->away($target);
    }
}
