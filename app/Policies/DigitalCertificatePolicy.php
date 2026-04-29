<?php

namespace App\Policies;

use App\Models\DigitalCertificates;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class DigitalCertificatesPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return false;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, DigitalCertificates $digitalCertificates): bool
    {
        return false;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return false;
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, DigitalCertificates $digitalCertificates): bool
    {
        return false;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, DigitalCertificates $digitalCertificates): bool
    {
        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, DigitalCertificates $digitalCertificates): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, DigitalCertificates $digitalCertificates): bool
    {
        return false;
    }
}
