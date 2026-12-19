<?php

namespace App\Enums;

enum AccessPermission: string
{
    case AccessDashboard = 'dashboard:access';
    case AccessService = 'service:access';
    case ViewFloor = 'floor:view';
    case ViewBillDetails = 'bills:view';
    case OpenBill = 'bills:open';
    case UpdateGuestCount = 'bills:update-guests';
    case TakeOrders = 'orders:take';
    case RequestPayment = 'bills:request-payment';
    case ResumeOrdering = 'bills:resume-ordering';
    case ViewRoles = 'roles:view';
    case ViewEmployees = 'employees:view';
    case InviteEmployees = 'employees:invite';
    case ViewInvitations = 'invitations:view';
    case AdministerInvitations = 'invitations:administer';
    case AssignRoles = 'roles:assign';
    case RemoveRoles = 'roles:remove';
    case ViewTerminals = 'terminals:view';
    case AuthorizeTerminals = 'terminals:authorize';
    case RevokeTerminals = 'terminals:revoke';

    public const SERVICE = [self::AccessService, self::ViewFloor, self::ViewBillDetails, self::OpenBill, self::UpdateGuestCount, self::TakeOrders];

    // Direct owner execution only. These actions are not binary role grants.
    public const PROTECTED_CHECKOUT = [self::RequestPayment, self::ResumeOrdering];

    public function isBranchScoped(): bool
    {
        return in_array($this, [...self::SERVICE, ...self::PROTECTED_CHECKOUT, self::ViewTerminals, self::AuthorizeTerminals, self::RevokeTerminals], true);
    }

    public function isPersonnelAdministration(): bool
    {
        return in_array($this, [self::InviteEmployees, self::AdministerInvitations, self::AssignRoles, self::RemoveRoles], true);
    }

    public function isGrantedToOwner(): bool
    {
        // An explicit catalog, not an allow-all fallback for future permissions.
        return in_array($this, [
            self::AccessDashboard, ...self::SERVICE, ...self::PROTECTED_CHECKOUT,
            self::ViewRoles, self::ViewEmployees, self::InviteEmployees,
            self::ViewInvitations, self::AdministerInvitations, self::AssignRoles, self::RemoveRoles,
            self::ViewTerminals, self::AuthorizeTerminals, self::RevokeTerminals,
        ], true);
    }
}
