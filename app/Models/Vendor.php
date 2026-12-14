<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Log;
use App\Models\User;
use App\Models\VendorRegistrationDocument;

class Vendor extends Model
{
    use Notifiable;

    /**
     * Channel resolvers — the Notifiable trait will dispatch mail to
     * whichever column we return here. Vendor mail is sent to the primary
     * `email` column; alerts can be CC'd via additional columns if needed.
     */
    public function routeNotificationForMail(): ?string
    {
        return $this->email ?: null;
    }

    protected $fillable = [
        'vendor_id',
        'name',
        'category',
        'category_other',
        'rating',
        'total_orders',
        'completed_orders',
        'on_time_deliveries',
        'status',
        'email',
        'phone',
        'alternate_phone',
        'bank_name',
        'account_name',
        'account_number',
        'address',
        'city',
        'state',
        'postal_code',
        'country_code',
        'tax_id',
        'contact_person',
        'contact_person_title',
        'contact_person_email',
        'contact_person_phone',
        'website',
        'year_established',
        'number_of_employees',
        'annual_revenue',
        'notes',
        'profile_completed',
        'onboarding_source',
        'onboarding_email_sent_at',
        'quickbooks_vendor_id',
    ];

    protected $casts = [
        'rating' => 'decimal:2',
        'total_orders' => 'integer',
        'completed_orders' => 'integer',
        'on_time_deliveries' => 'integer',
        'annual_revenue' => 'string',
        'profile_completed' => 'boolean',
        'onboarding_email_sent_at' => 'datetime',
    ];

    /**
     * Get RFQs associated with this vendor
     */
    public function rfqs(): BelongsToMany
    {
        return $this->belongsToMany(RFQ::class, 'rfq_vendors', 'vendor_id', 'rfq_id')
            ->withTimestamps();
    }

    /**
     * Get quotations submitted by this vendor
     */
    public function quotations(): HasMany
    {
        return $this->hasMany(Quotation::class, 'vendor_id');
    }

    /**
     * Get vendor registrations
     */
    public function registrations(): HasMany
    {
        return $this->hasMany(VendorRegistration::class, 'vendor_id');
    }

    /**
     * Get vendor documents
     */
    public function documents()
    {
        return $this->hasMany(VendorRegistrationDocument::class);
    }

    public function quickbooksMappings(): HasMany
    {
        return $this->hasMany(VendorQuickBooksMapping::class);
    }

    public function quickbooksCreationRequests(): HasMany
    {
        return $this->hasMany(QuickBooksVendorCreationRequest::class);
    }
    
    /**
     * Get vendor ratings
     */
    public function ratings(): HasMany
    {
        return $this->hasMany(VendorRating::class, 'vendor_id');
    }

    /**
     * Vendors added by name/email on a multi-line RFQ. They are never onboarded
     * to the portal; quotes and invoices are captured offline by procurement.
     */
    public const ONBOARDING_SOURCE_RFQ_EXTERNAL = 'rfq_external';

    /** Vendor statuses that may be invited to / assigned on a multi-line RFQ. */
    public const RFQ_ELIGIBLE_STATUSES = ['Active', 'Approved'];

    /**
     * Unregistered = added as an external RFQ vendor and has no portal login.
     */
    public function isUnregistered(): bool
    {
        if ($this->onboarding_source !== self::ONBOARDING_SOURCE_RFQ_EXTERNAL) {
            return false;
        }

        if ($this->relationLoaded('users')) {
            return $this->users->isEmpty();
        }

        return ! $this->users()->exists();
    }

    /**
     * Portal users linked to this vendor account.
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'vendor_id');
    }

    /**
     * Directory listings hide merged/inactive vendors unless explicitly requested.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<self>  $query
     * @return \Illuminate\Database\Eloquent\Builder<self>
     */
    public function scopeForDirectory($query, bool $includeInactive = false)
    {
        if (! $includeInactive) {
            $query->where('status', '!=', 'Inactive');
        }

        return $query;
    }

    /**
     * KYC label for API consumers. Matches the SCM portal, which shows every
     * directory vendor as Verified regardless of status or onboarding source.
     */
    public function kycStatus(): string
    {
        return 'Verified';
    }

    /**
     * Generate Vendor ID
     */
    public static function generateVendorId(): string
    {
        $lastVendor = self::orderBy('vendor_id', 'desc')->first();

        if ($lastVendor && preg_match('/V(\d+)/', $lastVendor->vendor_id, $matches)) {
            $lastNumber = (int) $matches[1];
            $newNumber = str_pad($lastNumber + 1, 3, '0', STR_PAD_LEFT);
        } else {
            $newNumber = '001';
        }

        return "V{$newNumber}";
    }

    public static function normalizeEmail(?string $email): string
    {
        return mb_strtolower(trim((string) $email));
    }

    public static function findByEmailCaseInsensitive(string $email): ?self
    {
        $normalized = self::normalizeEmail($email);
        if ($normalized === '') {
            return null;
        }

        return self::query()
            ->where(function ($query) use ($normalized) {
                $query->whereRaw('LOWER(TRIM(email)) = ?', [$normalized])
                    ->orWhereRaw('LOWER(TRIM(COALESCE(contact_person_email, \'\'))) = ?', [$normalized]);
            })
            ->orderBy('id')
            ->first();
    }

    public static function normalizeName(?string $name): string
    {
        $normalized = mb_strtolower(trim((string) $name));

        return (string) preg_replace('/\s+/', ' ', $normalized);
    }

    public static function findByNormalizedName(string $name): ?self
    {
        $normalized = self::normalizeName($name);
        if ($normalized === '') {
            return null;
        }

        return self::query()
            ->whereRaw('LOWER(TRIM(name)) = ?', [$normalized])
            ->orderBy('id')
            ->first();
    }

    /**
     * Resolve the vendors row for a portal login (role vendor). Uses
     * users.vendor_id when set; otherwise matches approved/active vendor by
     * user email or contact_person_email and persists vendor_id when found.
     */
    public static function forPortalUser(?User $user): ?Vendor
    {
        if (!$user) {
            return null;
        }

        $user->loadMissing('vendor');
        if ($user->vendor) {
            return $user->vendor;
        }

        if ($user->vendor_id) {
            $byId = self::find($user->vendor_id);
            if ($byId) {
                return $byId;
            }
        }

        $actsAsVendor = $user->scmRole() !== null && strcasecmp((string) $user->scmRole(), 'vendor') === 0;
        if (!$actsAsVendor && method_exists($user, 'hasRole')) {
            try {
                $actsAsVendor = $user->hasRole('vendor');
            } catch (\Throwable $e) {
                $actsAsVendor = false;
            }
        }
        if (!$actsAsVendor) {
            return null;
        }

        $email = trim((string) $user->email);
        if ($email === '') {
            return null;
        }

        $normalized = mb_strtolower($email);

        $candidates = self::query()
            ->where(function ($q) use ($normalized) {
                $q->whereRaw('LOWER(TRIM(email)) = ?', [$normalized])
                    ->orWhereRaw('LOWER(TRIM(COALESCE(contact_person_email, \'\'))) = ?', [$normalized]);
            })
            ->orderBy('id')
            ->get();

        $resolved = $candidates->first(function (Vendor $v) {
            return in_array(strtolower(trim((string) ($v->status ?? ''))), ['approved', 'active'], true);
        });

        if ($resolved && $user->vendor_id === null) {
            try {
                $user->forceFill(['vendor_id' => $resolved->id])->saveQuietly();
            } catch (\Throwable $e) {
                Log::warning('Vendor::forPortalUser could not persist users.vendor_id', [
                    'user_id' => $user->id,
                    'vendor_id' => $resolved->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $resolved;
    }
}
