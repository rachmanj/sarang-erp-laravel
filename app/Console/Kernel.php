<?php

namespace App\Console;

use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    /**
     * The Artisan commands provided by the application.
     *
     * @var array
     */
    protected $commands = [
        \App\Console\Commands\BackfillDeliveryOrderInventoryTransactions::class,
        \App\Console\Commands\BackfillSalesOrderLineDeliveredQty::class,
        \App\Console\Commands\BackfillSalesInvoiceItemCodes::class,
        \App\Console\Commands\DeleteSalesInvoices::class,
        \App\Console\Commands\FixSalesOrderApproval::class,
        \App\Console\Commands\EnsureOfficerRole::class,
        \App\Console\Commands\FixOverAllocatedDeliveryOrder::class,
        \App\Console\Commands\FixSaleTransactionWarehouseIds::class,
        \App\Console\Commands\FixDuplicateInventoryTransaction::class,
        \App\Console\Commands\FixPlasticWrapeFifoCorrectionCommand::class,
        \App\Console\Commands\RepairPurchaseInvoiceInventoryCommand::class,
        \App\Console\Commands\ReportPurchaseInvoiceInventoryDuplicates::class,
        \App\Console\Commands\RepairGrpoLinesFromPurchaseOrderPricingCommand::class,
        \App\Console\Commands\HelpReindexCommand::class,
        \App\Console\Commands\SyncDraftDocumentLineAmountsFromSalesOrders::class,
        \App\Console\Commands\ValidatePostedSalesInvoiceJournalsCommand::class,
        \App\Console\Commands\BackfillDraftSalesInvoiceLineAmountsCommand::class,
        \App\Console\Commands\RepairSalesReceiptBankJournalsCommand::class,
        \App\Console\Commands\MigrateLegacyBankReconciliationCommand::class,
        \App\Console\Commands\PurgeBankReconciliationSessionsCommand::class,
        \App\Console\Commands\RepairParentAccountPostingsCommand::class,
        \App\Console\Commands\RepairInventoryReserveJournalAccountsCommand::class,
        \App\Console\Commands\RepairWarehouseStockDrift::class,
        \App\Console\Commands\AuditWarehouseStock::class,
        \App\Console\Commands\BackfillTransactionWarehouseIds::class,
        \App\Console\Commands\RemoveDuplicateSaleTransactions::class,
        \App\Console\Commands\SeedCapitalAndFixedAssetsCommand::class,
        \App\Console\Commands\RunAuditCommand::class,
        \App\Console\Commands\WriteOffPhysicalCount::class,
        \App\Console\Commands\AuditCashAccountSync::class,
    ];

    /**
     * Get the Artisan application instance.
     *
     * @return \Illuminate\Console\Application
     */
    protected function getArtisan()
    {
        if (is_null($this->artisan)) {
            // Ensure commands are discovered before resolving
            if (! $this->commandsLoaded) {
                $this->discoverCommands();
            }

            $this->artisan = (new Artisan($this->app, $this->events, $this->app->version()))
                ->resolveCommands($this->commands);

            // Use our custom ContainerCommandLoader that sets Laravel instance
            $reflection = new \ReflectionClass($this->artisan);
            $property = $reflection->getProperty('commandMap');
            $property->setAccessible(true);
            $commandMap = $property->getValue($this->artisan);

            $this->artisan->setCommandLoader(
                new ContainerCommandLoader($this->app, $commandMap)
            );

            if ($this->symfonyDispatcher instanceof \Symfony\Component\EventDispatcher\EventDispatcher) {
                $this->artisan->setDispatcher($this->symfonyDispatcher);
                $this->artisan->setSignalsToDispatchEvent();
            }
        }

        return $this->artisan;
    }

    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('audit:run')->dailyAt('06:00');
    }
}
