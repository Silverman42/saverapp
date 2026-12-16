<?php

namespace App\Services;

use App\Support\MoneyFormatter;

class MetricDefinitionService
{
    public const VERSION = 16;

    /** @var list<string> Dashboard metrics fixed to the business-local today, whatever period is selected. */
    public const TODAY_METRICS = ['customers_registered_today', 'registration_fee_charged_today', 'service_charge_deducted_today', 'deposits_today'];

    /** @var array<string, string> Dashboard metric codes whose report section reproduces the same total at the same scope. */
    public const DRILL_DOWN_REPORTS = [
        'customers_registered_today' => 'customer-summary',
        'registration_fee_charged_today' => 'fees',
        'service_charge_deducted_today' => 'fees',
        'deposits_today' => 'contributions',
        'customer_liability' => 'customer-summary',
        'live_payout_reservations' => 'customer-summary',
        'available_savings' => 'customer-summary',
        'received_savings' => 'contributions',
        'received_fees' => 'contributions',
        'registration_fees' => 'contributions',
        'cash_received' => 'contributions',
        'wallet_received' => 'contributions',
        'wallet_liability' => 'customer-summary',
        'posted_receipt_count' => 'contributions',
        'agent_receivable' => 'reconciliation',
        'business_cash' => 'reconciliation',
    ];

    /** @var array<string, array{title: string, source: string, date_basis: string, definition: string}> */
    private const DEFINITIONS = [
        'gross_savings_withdrawals' => ['title' => 'Gross savings withdrawals', 'source' => 'ledger', 'date_basis' => 'posted occurrence date in period', 'definition' => 'Savings debited by posted withdrawals in the period, including moves from plans into wallets. Posted only; the state filter does not apply.'],
        'gross_wallet_withdrawals' => ['title' => 'Gross wallet withdrawals', 'source' => 'ledger', 'date_basis' => 'posted occurrence date in period', 'definition' => 'Wallet balance debited by posted wallet payouts in the period, before fees and deductions. Posted only; the state filter does not apply.'],
        'total_wallet_balance' => ['title' => 'Total wallet balance', 'source' => 'ledger', 'date_basis' => 'end of period', 'definition' => 'Customer wallet balance at the end of the selected period for the filtered Customers.'],
        'total_savings_balance' => ['title' => 'Total savings balance', 'source' => 'ledger', 'date_basis' => 'end of period', 'definition' => 'Customer plan savings balance at the end of the selected period for the filtered Customers.'],
        'wallet_withdrawals_cash' => ['title' => 'Wallet withdrawals (Cash)', 'source' => 'ledger', 'date_basis' => 'posted occurrence date in period', 'definition' => 'Wallet payouts paid in cash, in the app or recorded as paid outside the app.'],
        'wallet_withdrawals_bank' => ['title' => 'Wallet withdrawals (Bank Transfer – Payment Gateway)', 'source' => 'ledger', 'date_basis' => 'posted occurrence date in period', 'definition' => 'Wallet payouts sent to the Customer’s bank through the payout provider.'],
        'wallet_withdrawals_bank_transfer' => ['title' => 'Wallet withdrawals (Bank Transfer – Outside App)', 'source' => 'ledger', 'date_basis' => 'posted occurrence date in period', 'definition' => 'Wallet payouts made by bank transfer outside the app and recorded as paid outside platform.'],
        'customers_registered_today' => ['title' => 'Customers registered today', 'source' => 'customer management', 'date_basis' => 'business local today', 'definition' => 'Customer profiles created today in the business timezone within the authorized scope, including archived Customers.'],
        'registration_fee_charged_today' => ['title' => 'Registration fee charged today', 'source' => 'fee obligation entries', 'date_basis' => 'business local today', 'definition' => 'Registration fee assessments plus approved increases, less approved reductions, recorded today. Charged, not cash collected.'],
        'service_charge_deducted_today' => ['title' => 'Service charge deducted today', 'source' => 'fee savings applications', 'date_basis' => 'business local today', 'definition' => 'Plan (page) service charge taken from Customer savings today. Excludes registration and manual fees.'],
        'deposits_today' => ['title' => 'Deposits today', 'source' => 'verified collection receipts', 'date_basis' => 'business local today', 'definition' => 'Savings component of posted receipts with today’s received date, net of the plan service charge taken from savings; Agents see receipts they recorded. Excludes registration and other fees paid on top.'],
        'customer_liability' => ['title' => 'Customer savings liability', 'source' => 'ledger', 'date_basis' => 'at cutoff', 'definition' => 'Posted Customer savings liability, including archived Customers within the selected authorized scope.'],
        'live_payout_reservations' => ['title' => 'Live payout reservations', 'source' => 'withdrawals', 'date_basis' => 'at cutoff', 'definition' => 'Live gross reservations; not posted savings debits.'],
        'available_savings' => ['title' => 'Available savings', 'source' => 'ledger + withdrawals', 'date_basis' => 'at cutoff', 'definition' => 'Verified liability less live gross reservations, subtracted once.'],
        'received_savings' => ['title' => 'Customers Deposits (Liability)', 'source' => 'verified collection receipts', 'date_basis' => 'received date', 'definition' => 'Posted receipt savings component net of the plan service charge taken from savings; excludes registration and other fees paid on top, and remittances.'],
        'received_fees' => ['title' => 'Service Charge', 'source' => 'fee savings applications on posted receipts', 'date_basis' => 'received date', 'definition' => 'Plan service charge taken from Customer savings when the receipt made it due; excludes fees paid on top of savings and registration fees.'],
        'other_fees' => ['title' => 'Other fees paid', 'source' => 'verified collection receipts', 'date_basis' => 'received date', 'definition' => 'Non-registration fee tender paid on top of savings on the receipt; excludes registration fees and fees taken from savings.'],
        'registration_fees' => ['title' => 'Registration Fee', 'source' => 'verified collection receipts', 'date_basis' => 'received date', 'definition' => 'Registration fee tender on receipts; separate from savings and service charge.'],
        'cash_received' => ['title' => 'Cash tender received', 'source' => 'verified collection receipts', 'date_basis' => 'received date', 'definition' => 'Savings plus external fee tender on cash receipts only, counted once; excludes transfer, POS and configured Other methods.'],
        'wallet_received' => ['title' => 'Wallet-funded contributions', 'source' => 'verified collection receipts', 'date_basis' => 'received date', 'definition' => 'Savings plus fee tender funded from Customer wallets; moves existing Customer money between balances and is not new cash.'],
        'wallet_liability' => ['title' => 'Customer wallet balance', 'source' => 'ledger', 'date_basis' => 'at cutoff', 'definition' => 'Customer money moved out of plans into wallets and not yet paid out or contributed; separate from plan savings liability.'],
        'transfer_received' => ['title' => 'Transfer Tender', 'source' => 'verified collection receipts', 'date_basis' => 'received date', 'definition' => 'Savings plus external fee tender on bank transfer receipts only, counted once; excludes cash, POS and configured Other methods.'],
        'total_received' => ['title' => 'Total Deposits (Assets)', 'source' => 'verified collection receipts', 'date_basis' => 'received date', 'definition' => 'Savings plus external fee tender across supported methods, counted once; excludes remittances and subsequent clearing settlements.'],
        'posted_receipt_count' => ['title' => 'Posted receipts', 'source' => 'verified collection receipts', 'date_basis' => 'received date', 'definition' => 'Distinct verified receipts, not slot allocations.'],
        'agent_receivable' => ['title' => 'Agent cash responsibility', 'source' => 'ledger', 'date_basis' => 'at cutoff', 'definition' => 'Original recording-Agent responsibility after posted remittances; reassignment does not transfer it.'],
        'business_cash' => ['title' => 'Business cash custody', 'source' => 'ledger', 'date_basis' => 'at cutoff', 'definition' => 'Posted business cash asset; separate from profit and Customer savings.'],
        'batch_count' => ['title' => 'Collection batches', 'source' => 'collection batches', 'date_basis' => 'current batch state', 'definition' => 'Distinct original-Agent method batch versions, including linked supplements.'],
        'receipt_count' => ['title' => 'Batch receipts', 'source' => 'verified collection receipts', 'date_basis' => 'current batch state', 'definition' => 'Distinct posted receipts in the selected method batches.'],
        'gross_tender' => ['title' => 'Batch gross tender', 'source' => 'verified collection receipts', 'date_basis' => 'current batch state', 'definition' => 'Savings plus external fee tender counted once; not Customer liability or fee earnings.'],
        'savings_component' => ['title' => 'Batch savings component', 'source' => 'verified collection receipts', 'date_basis' => 'current batch state', 'definition' => 'Savings principal within batch gross tender.'],
        'external_fee_component' => ['title' => 'Batch external fee component', 'source' => 'verified collection receipts', 'date_basis' => 'current batch state', 'definition' => 'External fee tender within batch gross tender; not an additional cash receipt.'],
        'confirmed_remittances' => ['title' => 'Confirmed remittances', 'source' => 'verified cash remittances', 'date_basis' => 'current batch state', 'definition' => 'Posted transfers from original-Agent responsibility to business custody; not new Customer contributions.'],
        'bank_received' => ['title' => 'Confirmed bank custody', 'source' => 'verified bank receipts and clearing settlements', 'date_basis' => 'current batch state', 'definition' => 'Direct bank tender plus posted clearing-to-bank settlements; settlement is not new Customer tender.'],
        'pending_settlement' => ['title' => 'Pending clearing settlement', 'source' => 'verified clearing receipts and settlements', 'date_basis' => 'current batch state', 'definition' => 'Original clearing tender less confirmed bank settlement, separate from Agent cash debt.'],
        'unremitted' => ['title' => 'Unremitted cash', 'source' => 'verified cash batches', 'date_basis' => 'current batch state', 'definition' => 'Agent-custody tender less confirmed cash remittances; separate from unexplained variance and Customer liability.'],
        'open_exceptions' => ['title' => 'Open batch exceptions', 'source' => 'collection exceptions', 'date_basis' => 'current batch state', 'definition' => 'Unresolved owner exceptions in selected method batches; no financial write-off is implied.'],
        'gross_assessed' => ['title' => 'Gross fees assessed', 'source' => 'fee obligation entries', 'date_basis' => 'entry recorded time', 'definition' => 'Original fee assessments recorded in the selected period; not cash or recognized income.'],
        'assessment_increase' => ['title' => 'Assessment increases', 'source' => 'fee obligation entries', 'date_basis' => 'entry recorded time', 'definition' => 'Approved increases to fee assessments recorded in the selected period; not cash.'],
        'assessment_reduction' => ['title' => 'Assessment reductions', 'source' => 'fee obligation entries', 'date_basis' => 'entry recorded time', 'definition' => 'Approved reductions to fee assessments recorded in the selected period; not cash.'],
        'waived_fees' => ['title' => 'Fees waived', 'source' => 'fee obligation entries', 'date_basis' => 'entry recorded time', 'definition' => 'Waivers recorded in the selected period; no cash was received.'],
        'external_fees_received' => ['title' => 'External fees received', 'source' => 'verified collection fee components', 'date_basis' => 'receipt received date', 'definition' => 'Posted external fee component only; excludes savings principal and does not count gross tender again.'],
        'outstanding_fee_obligations' => ['title' => 'Outstanding fee obligations', 'source' => 'fee obligation entries', 'date_basis' => 'current entry-derived balance', 'definition' => 'Distinct scoped obligations with a positive unpaid balance; not cash received or recognized income.'],
        'outstanding_fees' => ['title' => 'Outstanding fees', 'source' => 'fee obligation entries', 'date_basis' => 'current entry-derived balance', 'definition' => 'Assessed fees plus increases, less reductions, net settlement and waivers. Does not debit Customer savings by itself.'],
        'gross_withdrawal' => ['title' => 'Gross debit', 'source' => 'ledger', 'date_basis' => 'business occurrence date', 'definition' => 'Customer savings or wallet balance debited by posted payouts; equals amount paid plus withdrawal fees and deductions.'],
        'amount_paid' => ['title' => 'Amount paid', 'source' => 'ledger', 'date_basis' => 'business occurrence date', 'definition' => 'Cash delivered or bank transfer sent by posted payouts; returns and compensation are linked separately.'],
        'withdrawal_fee' => ['title' => 'Withdrawal fees', 'source' => 'ledger', 'date_basis' => 'business occurrence date', 'definition' => 'Fees recognized in original payout postings.'],
        'withdrawal_deduction' => ['title' => 'Withdrawal deductions', 'source' => 'ledger', 'date_basis' => 'business occurrence date', 'definition' => 'Non-fee deductions in original payout postings.'],
        'fee_activity_amount' => ['title' => 'Posted amount', 'source' => 'ledger', 'date_basis' => 'business occurrence date', 'definition' => 'Amounts of the posted fee activity in this section, by business occurrence date; compensation is linked, not netted.'],
        'fee_activity_count' => ['title' => 'Posted records', 'source' => 'ledger', 'date_basis' => 'business occurrence date', 'definition' => 'Distinct posted records in this section.'],
        'posted_payouts' => ['title' => 'Posted payouts', 'source' => 'ledger', 'date_basis' => 'business occurrence date', 'definition' => 'Distinct posted payout postings, including those later compensated.'],
        'refund_payable' => ['title' => 'Refund payable', 'source' => 'ledger', 'date_basis' => 'at cutoff', 'definition' => 'Posted refund amounts owed to Customers and not yet paid; not cash and not fee income.'],
        'customers_with_refund_payable' => ['title' => 'Customers owed refunds', 'source' => 'ledger', 'date_basis' => 'at cutoff', 'definition' => 'Distinct scoped Customers with a positive posted refund payable.'],
        'unreconciled_batches' => ['title' => 'Cash batches needing reconciliation', 'source' => 'verified collection batches', 'date_basis' => 'current batch state', 'definition' => 'Distinct original-Agent batch revisions that are not reconciled, including unresolved supplements.'],
        'required_slots' => ['title' => 'Agreed contribution slots', 'source' => 'current plan terms and slots', 'date_basis' => 'current plan revision', 'definition' => 'Agreed slots across the selected plans; a target, not received money.'],
        'fully_funded_slots' => ['title' => 'Fully funded slots', 'source' => 'verified collection allocations', 'date_basis' => 'current allocation state', 'definition' => 'Active slots whose net allocated principal equals the agreed slot amount.'],
        'partially_funded_slots' => ['title' => 'Partially funded slots', 'source' => 'verified collection allocations', 'date_basis' => 'current allocation state', 'definition' => 'Active slots with positive funding below their agreed amount.'],
        'unfunded_slots' => ['title' => 'Unfunded slots', 'source' => 'current plan slots and verified allocations', 'date_basis' => 'current allocation state', 'definition' => 'Active slots with no allocated principal; this does not classify them as due or missed.'],
        'funded_principal' => ['title' => 'Funded principal', 'source' => 'verified collection allocations', 'date_basis' => 'current allocation state', 'definition' => 'Principal allocated to active plan slots, separate from current savings liability.'],
        'remaining_scheduled_target' => ['title' => 'Remaining scheduled target', 'source' => 'current plan terms and verified allocations', 'date_basis' => 'current allocation state', 'definition' => 'Agreed target less allocated principal; not an amount due or an available savings balance.'],
    ];

    /** @return array<string, mixed> */
    public function make(string $code, string $title, ?int $value, string $unit, string $source, string $dateBasis, string $definition): array
    {
        $metadata = self::DEFINITIONS[$code] ?? ['title' => $title, 'source' => $source, 'date_basis' => $dateBasis, 'definition' => $definition];

        return ['code' => $code, ...$metadata, 'definition_version' => self::VERSION, 'value' => $value, 'unit' => $unit,
            'display' => $value === null ? 'Not available' : ($unit === 'NGN' ? MoneyFormatter::formatNaira($value) : number_format($value)),
            'scope_note' => $definition, 'drill_down' => null,
            'drill_down_reason' => 'Owner links reauthorize at their current cutoff; matching historical aggregate drill-down is unavailable.'];
    }
}
