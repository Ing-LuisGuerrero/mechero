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
    case ApproveGuestUpdates = 'bills:approve-guest-updates';
    case TakeOrders = 'orders:take';
    case ViewOwnTableHistory = 'bills:view-own-history';
    case ViewAnyTableHistory = 'bills:view-any-history';
    case ViewTickets = 'tickets:view';
    case RequestPayment = 'bills:request-payment';
    case ResumeOrdering = 'bills:resume-ordering';
    case CancelOwnEmptyBills = 'bills:cancel-own-empty';
    case CancelAnyEmptyBill = 'bills:cancel-any-empty';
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

    public const SERVICE_ROLE_GRANTS = [
        self::AccessService, self::ViewFloor, self::ViewBillDetails, self::OpenBill,
        self::UpdateGuestCount, self::ApproveGuestUpdates, self::TakeOrders, self::ViewOwnTableHistory, self::ViewAnyTableHistory,
    ];

    // Direct owner execution only. These actions are not binary role grants.
    public const PROTECTED_BILL_ACTIONS = [self::RequestPayment, self::ResumeOrdering, self::CancelOwnEmptyBills, self::CancelAnyEmptyBill];

    public const SERVICE = [...self::SERVICE_ROLE_GRANTS, ...self::PROTECTED_BILL_ACTIONS];

    public function isBranchScoped(): bool
    {
        return in_array($this, [...self::SERVICE, self::ViewTickets, self::ViewTerminals, self::AuthorizeTerminals, self::RevokeTerminals], true);
    }

    public function isPersonnelAdministration(): bool
    {
        return in_array($this, [self::InviteEmployees, self::AdministerInvitations, self::AssignRoles, self::RemoveRoles], true);
    }

    public function isGrantedToOwner(): bool
    {
        // An explicit catalog, not an allow-all fallback for future permissions.
        return in_array($this, [
            self::AccessDashboard, ...self::SERVICE,
            self::ViewRoles, self::ViewEmployees, self::InviteEmployees,
            self::ViewInvitations, self::AdministerInvitations, self::AssignRoles, self::RemoveRoles,
            self::ViewTerminals, self::AuthorizeTerminals, self::RevokeTerminals,
        ], true);
    }
}
