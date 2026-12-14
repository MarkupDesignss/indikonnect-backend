<?php

namespace App\Services\Identity;

use App\Models\User;
use Illuminate\Validation\ValidationException;

final class ManualRegistrationReadiness
{
    public function check(User $user): array
    {
        $result = [
            'can_submit_registration' => false,
            'registration_completed' => false,
            'can_login' => false,
        ];

        if ($user->account_type !== 'distributor'
            || !$user->is_active) {
            return $result;
        }

        $profile = VerifiedKyc::profile($user);

        try {
            if ($user->is_registered) {
                $result['registration_completed'] = true;

                VerifiedKyc::assertApproved(
                    $user,
                    $profile
                );

                $result['can_login'] = true;

                return $result;
            }

            VerifiedKyc::assertComplete(
                $user,
                $profile
            );

            $result['can_submit_registration'] =
                (int) $user->registration_step === 6;

            return $result;

        } catch (ValidationException $e) {
            return $result;
        }
    }
}