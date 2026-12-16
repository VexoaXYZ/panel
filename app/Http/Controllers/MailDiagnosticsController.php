<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Workspace;
use App\Support\Audit\Audited;
use App\Support\Edition;
use App\Support\Mail\MailHealth;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class MailDiagnosticsController extends Controller
{
    #[Audited]
    public function test(Request $request, Workspace $workspace): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user !== null && Edition::installAdmin($user, $workspace), 404);

        $error = MailHealth::sendTest($user);
        Activity::record($workspace, 'panel.mail_test', $user->email, meta: ['failed' => $error !== null]);
        if ($error !== null) {
            throw ValidationException::withMessages(['mail' => __('The test email wasn’t sent: :error', ['error' => $error])]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Test email sent to :email.', ['email' => $user->email])]);

        return back();
    }
}
