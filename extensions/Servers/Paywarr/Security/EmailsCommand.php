<?php

namespace Paymenter\Extensions\Servers\Wizarr\Security;

use Illuminate\Console\Command;

/**
 * php artisan paywarr:emails          accounts that share an address apart from case
 * php artisan paywarr:emails --fix    also bring every other address to lower case
 *
 * Never merges, deletes or changes the accounts in a conflict, or any role.
 */
class EmailsCommand extends Command
{
    protected $signature = 'paywarr:emails {--fix : Trim and lower-case every address that is not in a conflict}';

    protected $description = 'Lists accounts that share an email address apart from case (Paywarr)';

    public function handle(): int
    {
        if ($this->option('fix')) {
            $changed = Emails::normalize();
            $this->line('Paywarr: ' . $changed . ' email address(es) trimmed and put in lower case.');
        }
        $conflicts = Emails::conflicts();
        if ($conflicts === []) {
            $this->line('Paywarr: every email address belongs to one account.');

            return self::SUCCESS;
        }
        $this->warn('Paywarr: ' . count($conflicts) . ' email address(es) are shared by several accounts apart from case. A sign-in with another case than the stored one is refused for them.');
        foreach ($conflicts as $address => $rows) {
            $this->line('  ' . $address . ': ' . implode(', ', array_map(fn ($r) => '#' . $r['id'] . ' ' . $r['email'], $rows)));
        }
        $this->line('Give one of each pair another address (Admin → Users), then run this again.');

        return self::SUCCESS;
    }
}
