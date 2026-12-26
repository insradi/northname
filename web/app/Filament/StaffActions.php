<?php

namespace App\Filament;

use App\Enums\StaffAbility;

/**
 * Every custom admin action, by name, and the ability it needs (P55). AdminPanelProvider authorises each action as it
 * is made, so an action a role may not use is hidden and refused. StaffRolesTest fails when an action in app/Filament
 * is missing here, so a new action has to be given an ability.
 */
final class StaffActions
{
    /** @var array<string, StaffAbility> */
    public const ABILITIES = [
        // Registry work
        'retry' => StaffAbility::ManageRegistry,
        'cancelOperation' => StaffAbility::ManageRegistry,
        'doneByHand' => StaffAbility::ManageRegistry,
        'take' => StaffAbility::ManageRegistry,
        'done' => StaffAbility::ManageRegistry,
        'failed' => StaffAbility::ManageRegistry,
        'showAuthCode' => StaffAbility::ManageRegistry,
        'acceptDrift' => StaffAbility::ManageRegistry,
        'dismissDrift' => StaffAbility::ManageRegistry,
        'checkDriftAgain' => StaffAbility::ManageRegistry,
        'checkRegistriesNow' => StaffAbility::ManageRegistry,

        // Customers and orders
        'startRecovery' => StaffAbility::SupportCustomers,
        'completeRecovery' => StaffAbility::SupportCustomers,
        'cancelRecovery' => StaffAbility::SupportCustomers,
        'clearUndeliverable' => StaffAbility::SupportCustomers,
        'approveOrder' => StaffAbility::SupportCustomers,
        'correctHolder' => StaffAbility::SupportCustomers,
        'hideHolder' => StaffAbility::SupportCustomers,
        'pauseForwarding' => StaffAbility::SupportCustomers,
        'resumeForwarding' => StaffAbility::SupportCustomers,
        'revokeApiToken' => StaffAbility::SupportCustomers,
        'removeWebhook' => StaffAbility::SupportCustomers,

        // Abuse reports (P48); the restricted queue itself is only open to HandleRestrictedReports
        'addAbuseReport' => StaffAbility::SupportCustomers,
        'takeAbuseReport' => StaffAbility::SupportCustomers,
        'notifyAbuseHolder' => StaffAbility::SupportCustomers,
        'suspendDomain' => StaffAbility::SupportCustomers,
        'liftSuspension' => StaffAbility::SupportCustomers,
        'closeAbuseReport' => StaffAbility::SupportCustomers,
        'recordHotlineReport' => StaffAbility::HandleRestrictedReports,

        // Support requests (P58)
        'replyToTicket' => StaffAbility::SupportCustomers,
        'addTicketNote' => StaffAbility::SupportCustomers,
        'takeTicket' => StaffAbility::SupportCustomers,
        'assignTicket' => StaffAbility::SupportCustomers,
        'addCustomerMessage' => StaffAbility::SupportCustomers,
        'closeTicket' => StaffAbility::SupportCustomers,
        'reopenTicket' => StaffAbility::SupportCustomers,

        // Notices to every customer (P56)
        'useUsualText' => StaffAbility::NotifyCustomers,
        'sendNotice' => StaffAbility::NotifyCustomers,
        'sendNoticeToMe' => StaffAbility::NotifyCustomers,
        'stopNotice' => StaffAbility::NotifyCustomers,
        'continueNotice' => StaffAbility::NotifyCustomers,
        'showNoticeOnSite' => StaffAbility::NotifyCustomers,

        // Money arriving
        'recordBankPayment' => StaffAbility::RecordPayments,
        'importBankStatement' => StaffAbility::RecordPayments,
        'assignBankEntry' => StaffAbility::RecordPayments,
        'ignoreBankEntry' => StaffAbility::RecordPayments,
        'runNow' => StaffAbility::RecordPayments,

        // Money leaving
        'rejectOrder' => StaffAbility::Refund,
        'refundToPaymentMethod' => StaffAbility::Refund,
        'refundToCredit' => StaffAbility::Refund,
        'refundByBankTransfer' => StaffAbility::Refund,
        'payOutCredit' => StaffAbility::Refund,
        'markSent' => StaffAbility::Refund,
        'cancelRefund' => StaffAbility::Refund,
        'giveInvitationCredit' => StaffAbility::Refund,
        'refuseInvitation' => StaffAbility::Refund,

        // Freezes
        'freeze' => StaffAbility::Freeze,
        'lift' => StaffAbility::Freeze,

        // One's own emails about the admin (P56); an owner may switch anybody's (StaffResource)
        'staffEmails' => StaffAbility::View,

        // Downloads and ways to other pages
        'pdf' => StaffAbility::View,
        'showHolderOperation' => StaffAbility::View,

        // Our renewals
        'detectOwnRenewals' => StaffAbility::ManageOwnRenewals,
        'markOwnRenewalRenewed' => StaffAbility::ManageOwnRenewals,

        // Configuration
        'importDynadotEndings' => StaffAbility::Configure,
        'importTemplate' => StaffAbility::Configure,
        'approveTemplate' => StaffAbility::Configure,
        'disableTemplate' => StaffAbility::Configure,
        'testConnection' => StaffAbility::Configure,
        'removeSecret' => StaffAbility::Configure,
        'sendTestEmail' => StaffAbility::Configure,
        'showRecoveryKit' => StaffAbility::Configure,
        'confirmRecoveryKit' => StaffAbility::Configure,
        'changeStaffRole' => StaffAbility::Configure,

        // Backups and monitoring (P04)
        'backUpNow' => StaffAbility::Configure,
        'testBackupStorage' => StaffAbility::Configure,
        'checkRestoreNow' => StaffAbility::Configure,
        'showSftpKey' => StaffAbility::Configure,
        'sendTestAlert' => StaffAbility::Configure,

        // Looking from outside (P56)
        'lookFromOutside' => StaffAbility::Configure,
        'showOutsideSettings' => StaffAbility::Configure,
        'forgetOutsideWatcher' => StaffAbility::Configure,
    ];

    /**
     * Names Filament's own actions use too, so they can't be keyed here; what guards them instead.
     *
     * @var array<string, string>
     */
    public const GUARDED_ELSEWHERE = [
        'save' => 'Settings pages open only to roles that may configure (SettingsPage::canAccess), and Filament\'s own edit pages save under the same name.',
    ];
}
