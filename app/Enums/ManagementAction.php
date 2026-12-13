<?php

namespace App\Enums;

/** Management is never a snapshot grant or a delegation-list entry. */
enum ManagementAction
{
    case ViewRestaurantConfiguration;
    case EditRestaurantConfiguration;
    case WithdrawRestaurant;
    case ReactivateRestaurant;
    case ViewBranchConfigurationAndReadiness;
    case EditBranchConfiguration;
    case CreateBranches;
    case ChangeHeadquarters;
    case ActivateBranches;
    case SuspendBranches;
    case ReactivateBranches;
    case CloseBranches;
    case ViewClosedBranches;
    case ReopenBranches;
    case ViewBranchResources;
    case ConfigureTables;
    case ConfigurePhysicalZones;
    case ConfigureWorkAreas;
    case AssignProductWorkAreas;
    case ViewSharedCatalog;
    case ViewBranchMenuConfiguration;
    case CreateProducts;
    case DuplicateProducts;
    case EditSharedProductDefinitions;
    case EditRestaurantCatalogPrices;
    case CreateCategories;
    case EditAndReorderCategories;
    case DeleteCategories;
    case CreateLabels;
    case RenameLabels;
    case DeleteLabels;
    case ChangeGlobalProductState;
    case WithdrawProductsFromMenu;
    case DeleteProducts;
    case EditBranchCatalogPrices;
    case SetBranchCatalogEnablement;
    case EditBranchProductSchedules;
    case ManageBranchSoldOutState;
    case PublishSharedCommercialChanges;
    case PublishBranchCommercialChanges;
    case DiscardSharedCommercialChanges;
    case DiscardBranchCommercialChanges;

    public function ownerScope(): PermissionScope
    {
        return match ($this) {
            self::ViewRestaurantConfiguration, self::EditRestaurantConfiguration, self::CreateBranches,
            self::WithdrawRestaurant, self::ReactivateRestaurant,
            self::ChangeHeadquarters, self::ViewSharedCatalog, self::CreateProducts, self::DuplicateProducts,
            self::EditSharedProductDefinitions, self::EditRestaurantCatalogPrices, self::CreateCategories,
            self::EditAndReorderCategories, self::DeleteCategories, self::CreateLabels, self::RenameLabels,
            self::DeleteLabels, self::ChangeGlobalProductState, self::WithdrawProductsFromMenu,
            self::DeleteProducts, self::PublishSharedCommercialChanges, self::DiscardSharedCommercialChanges => PermissionScope::Restaurant,
            self::ViewBranchConfigurationAndReadiness, self::EditBranchConfiguration, self::ActivateBranches,
            self::SuspendBranches, self::ReactivateBranches, self::CloseBranches, self::ViewClosedBranches, self::ReopenBranches,
            self::ViewBranchResources, self::ConfigureTables,
            self::ConfigurePhysicalZones, self::ConfigureWorkAreas, self::AssignProductWorkAreas,
            self::ViewBranchMenuConfiguration, self::EditBranchCatalogPrices, self::SetBranchCatalogEnablement,
            self::EditBranchProductSchedules, self::ManageBranchSoldOutState, self::PublishBranchCommercialChanges,
            self::DiscardBranchCommercialChanges => PermissionScope::AllBranches,
        };
    }

    public function isRead(): bool
    {
        return in_array($this, [self::ViewRestaurantConfiguration, self::ViewBranchConfigurationAndReadiness, self::ViewClosedBranches,
            self::ViewBranchResources, self::ViewSharedCatalog, self::ViewBranchMenuConfiguration], true);
    }
}
