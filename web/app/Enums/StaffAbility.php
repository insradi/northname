<?php

namespace App\Enums;

/**
 * What a staff member may do in the admin (P55). Every custom admin action needs one (App\Filament\StaffActions), and
 * each StaffRole is a set of them.
 */
enum StaffAbility: string
{
    /** Every list, detail page, report and download. */
    case View = 'view';

    /**
     * Customers and orders: 2FA recoveries, undeliverable addresses, approving an order held for review, abuse reports
     * (P48), and answering support requests and keeping the canned replies (P58).
     */
    case SupportCustomers = 'support_customers';

    /** The restricted abuse queue: reports of child sexual abuse material (P48). Owners only. */
    case HandleRestrictedReports = 'handle_restricted_reports';

    /** Registry work: retrying and cancelling operations, .ax tasks, differences with the registries. */
    case ManageRegistry = 'manage_registry';

    /** Money arriving: bank payments, bank statements and lines, the payment reconciliation. */
    case RecordPayments = 'record_payments';

    /** Money leaving: every refund, paying out credit, rejecting an order held for review. */
    case Refund = 'refund';

    /** Freezing an account and lifting the freeze. */
    case Freeze = 'freeze';

    /** Northname's own renewals: adding, changing and marking them renewed. */
    case ManageOwnRenewals = 'manage_own_renewals';

    /** Settings, the catalogue, VAT rates, Domain Connect templates and staff roles. */
    case Configure = 'configure';

    /** Writing to every customer at once (P56). Owners only. */
    case NotifyCustomers = 'notify_customers';
}
