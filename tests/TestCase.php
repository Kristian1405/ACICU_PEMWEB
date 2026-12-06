<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    /** Buat user dan daftarkan emailnya sebagai admin ACICU. */
    protected function adminUser(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        config(['acicu.admin_emails' => [$user->email]]);

        return $user;
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
