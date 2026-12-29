<?php

namespace App\Http\Resources;

use App\Domains\Booking\Support\BookingMessageAccess;
use App\Domains\Partner\Support\PartnerFinanceSupportAccess;
use App\Domains\Partner\Support\PartnerReadAccess;
use App\Domains\Partner\Support\PartnerTeamAccess;
use App\Domains\Partner\Support\ReviewResponderAccess;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
            'locale' => $this->locale,
            'email_verified' => ! is_null($this->email_verified_at),
            'created_at' => $this->created_at,
            'last_login_at' => $this->last_login_at,
        ];

        if ($this->role === 'partner') {
            $context = PartnerTeamAccess::resolveStaffContext($this->resource);
            if ($context !== null) {
                $isUnrestrictedOwner = $context['is_owner']
                    && ! PartnerReadAccess::isRestricted($this->resource)
                    && $this->resource->tokenCan('*');
                $partner = $context['partner'];

                $data['partner_team'] = [
                    'role' => $context['membership']->role,
                    'is_owner' => $isUnrestrictedOwner,
                    'membership_id' => (int) $context['membership']->getKey(),
                    'navigation' => [
                        'dashboard' => $isUnrestrictedOwner || PartnerTeamAccess::allows($this->resource, PartnerReadAccess::DASHBOARD),
                        'tours' => $isUnrestrictedOwner || PartnerTeamAccess::allows($this->resource, PartnerTeamAccess::TOURS_READ),
                        'bookings' => $isUnrestrictedOwner || PartnerTeamAccess::allows($this->resource, PartnerReadAccess::LIST),
                        'booking_messages' => $isUnrestrictedOwner || BookingMessageAccess::allows($this->resource, BookingMessageAccess::READ),
                        'finance' => $isUnrestrictedOwner || PartnerFinanceSupportAccess::allows($this->resource, PartnerFinanceSupportAccess::FINANCE_READ),
                        'reviews' => $isUnrestrictedOwner || ReviewResponderAccess::allowsRead($this->resource, $partner),
                        'team' => $isUnrestrictedOwner,
                        'profile' => true,
                        'stripe_onboarding' => $isUnrestrictedOwner,
                    ],
                ];
            }
        }

        return $data;
    }
}
