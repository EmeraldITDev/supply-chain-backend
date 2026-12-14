<?php

namespace App\Support;

use App\Models\RFQ;
use App\Models\User;

/**
 * Access rules for the multi-line RFQ module.
 *
 * - Creator: the department's designated requisition creator (User Management), procurement
 *   (PM, SCD, procurement officers) and admins. A reviewer's own RFQ is approved on submit.
 * - Reviewer: Procurement Manager or Supply Chain Director (either can approve); admins may act as either.
 * - Award approval: a PM award needs SCD approval; an SCD (or admin) award is final.
 */
final class RfqRoles
{
    /** Read-only visibility for leadership. */
    private const READ_ONLY_ROLES = ['executive', 'chairman'];

    /** Procurement roles that raise RFQs in addition to designated creators (reviewers are added below). */
    private const PROCUREMENT_CREATOR_ROLES = ['procurement_officer'];

    /**
     * Designated requisition creators, plus procurement (PM, SCD, procurement officers) and admins.
     */
    public static function canCreate(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return ($user->designated_requisition_creator ?? false) === true
            || self::isReviewer($user)
            || UserRoleNormalizer::hasSupplyChainRole($user, self::PROCUREMENT_CREATOR_ROLES);
    }

    public static function isReviewer(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        if (self::isAdmin($user)) {
            return true;
        }

        return UserRoleNormalizer::hasSupplyChainRole($user, ['procurement_manager', 'supply_chain_director']);
    }

    /**
     * Supply Chain Director (or admin): may approve awards and make final awards.
     */
    public static function isScd(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        if (self::isAdmin($user)) {
            return true;
        }

        return UserRoleNormalizer::hasSupplyChainRole($user, 'supply_chain_director');
    }

    public static function isCreatorOf(?User $user, RFQ $rfq): bool
    {
        return $user !== null && (int) $rfq->created_by === (int) $user->id;
    }

    public static function canView(?User $user, RFQ $rfq): bool
    {
        if ($user === null) {
            return false;
        }

        return self::isCreatorOf($user, $rfq)
            || self::isReviewer($user)
            || UserRoleNormalizer::hasSupplyChainRole($user, self::READ_ONLY_ROLES);
    }

    /**
     * Whether the user may list RFQs beyond their own.
     */
    public static function canViewAll(?User $user): bool
    {
        return $user !== null
            && (self::isReviewer($user) || UserRoleNormalizer::hasSupplyChainRole($user, self::READ_ONLY_ROLES));
    }

    private static function isAdmin(User $user): bool
    {
        return (bool) ($user->is_admin ?? false)
            ||UserRoleNormalizer::hasSupplyChainRole($user, 'admin');
    }
}
