<?php

// Base data for scripts/proof-serve.sh: user 1 and the "acme" workspace on Pro. Seed files passed
// to proof-serve run after this and build on these two records.

use App\Enums\Plan;
use App\Models\User;
use App\Models\Workspace;

$user = User::factory()->create([
    'name' => 'Tyrese',
    'email' => 'proof@example.com',
    'password' => bcrypt('proof-password-1'),
    'email_verified_at' => now(),
]);

$workspace = Workspace::factory()->onPlan(Plan::Pro)->create([
    'owner_id' => $user->id,
    'name' => 'Acme',
    'slug' => 'acme',
]);
$workspace->members()->syncWithoutDetaching([$user->id => ['role' => 'owner']]);
