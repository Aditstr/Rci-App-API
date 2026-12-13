<?php

use App\Models\LegalCase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('case.{id}', function ($user, $id) {
    $case = LegalCase::find($id);
    if (! $case) {
        return false;
    }

    // Consultations use their own channel, never the paid case channel.
    if ($case->consultation_status !== null) {
        return false;
    }

    // Only the client who created the case, or the assigned expert, can join the channel
    return (int) $user->id === (int) $case->client_id || (int) $user->id === (int) $case->expert_id;
});

Broadcast::channel('consultation.{publicRef}', function ($user, $publicRef) {
    $case = LegalCase::where('public_ref', $publicRef)
        ->whereNotNull('consultation_status')
        ->first();

    if (! $case) {
        return false;
    }

    // public_ref is visible in the paralegal queue, so the policy is the gate.
    return Gate::forUser($user)->allows('message', $case);
});
