<?php

namespace App\Http\Controllers;

use App\Models\Workspace;
use App\Support\Edition;
use App\Support\SupportBundle\Redactor;
use App\Support\SupportBundle\SupportBundle;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SupportBundleController extends Controller
{
    public function __invoke(Request $request, Workspace $workspace): BinaryFileResponse
    {
        abort_unless(Edition::installAdmin($request->user(), $workspace), 404);

        $path = (new SupportBundle(Redactor::fromConfig()))->zip();

        return response()->download($path, 'serveros-support-'.now()->format('Y-m-d-His').'.zip', [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'no-store',
        ])->deleteFileAfterSend();
    }
}
