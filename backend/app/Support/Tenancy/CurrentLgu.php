<?php

namespace App\Support\Tenancy;

use App\Models\Lgu;

/**
 * The LGU the current request (or job) acts for. Set by ResolveLgu from the signed-in user;
 * empty for guests, the console, and super admins working across LGUs.
 * Registered as a scoped singleton, so it resets between requests and jobs.
 */
class CurrentLgu
{
    private ?Lgu $lgu = null;

    public function set(?Lgu $lgu): void
    {
        $this->lgu = $lgu;
    }

    public function get(): ?Lgu
    {
        return $this->lgu;
    }

    public function id(): ?int
    {
        return $this->lgu?->id;
    }

    public function has(): bool
    {
        return $this->lgu !== null;
    }

    public function clear(): void
    {
        $this->lgu = null;
    }
}
