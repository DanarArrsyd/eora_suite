<?php

declare(strict_types=1);

namespace App\Modules\Planning\Console;

use App\Modules\Planning\Demo\DemoM5;
use App\Platform\Console\ReadsTextInput;
use App\Platform\Demo\DemoSpec;
use App\Platform\Exceptions\DomainProblem;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Local UAT data (doc 34 §1 step 11, M5 exit): `php artisan eora:demo:m5` after `eora:demo:master` and `eora:demo:stock`
 * runs the M5 slice through the real endpoints (DemoM5). Safe to repeat; refused in production.
 */
final class LoadDemoM5 extends Command
{
    use ReadsTextInput;

    protected $signature = 'eora:demo:m5 {--code=demo-stamping : Tenant code of a seeded demo tenant with its sample master data and opening stock}';

    protected $description = 'Run the M5 slice (forecast → SO → MPS → MRP → planned WO → … → ship, and the sheet 25 pcs reconciliation case) through the real endpoints (local UAT only)';

    public function handle(DemoM5 $demo): int
    {
        if ($this->laravel->environment('production')) {
            $this->error('The M5 demo never runs in production.');

            return self::FAILURE;
        }
        try {
            $spec = new DemoSpec($this->textOption('code'));
            $done = $demo->run($spec, fn (string $line) => $this->line($line));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        } catch (DomainProblem $e) {
            // a step refused half-way (it is a RuntimeException too): what was done stays, running again finishes
            $this->error("A step was refused: {$e->title}. {$e->detail} Fix it and run the command again to finish.");

            return self::FAILURE;
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (ValidationException $e) {
            $this->error('A step was refused: '.implode(' ', array_merge(...array_values($e->errors()))).' Fix it and run the command again to finish.');

            return self::FAILURE;
        }
        $this->info(sprintf('M5 demo done in %s: %s → %s → %s (partly shipped); sheet case %s on %s closed by two people. See PPIC → Control Tower and Traceability → Reconciliation Cases.',
            $spec->code, $done['so'], $done['wo'], $done['shipment'], $done['case'], $done['sheetWo']));

        return self::SUCCESS;
    }
}
