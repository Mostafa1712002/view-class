<?php

namespace App\Console\Commands;

use App\Support\AwwalPlus\AwwalPlusHealth as Health;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

class AwwalPlusHealth extends Command
{
    protected $signature = 'awwal-plus:health';

    protected $description = 'فحص حالة مزامنة الأول بلس';

    public function handle(Health $health): int
    {
        if (! config('awwal_plus.sync')) {
            $this->info(__('sprint4.subjects.plus.disabled'));

            return self::SUCCESS;
        }

        $result = $health->check();
        foreach ($result['items'] as $item) {
            $detail = is_array($item['detail'])
                ? json_encode($item['detail'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
                : $item['detail'];
            $detail = OutputFormatter::escape(str_replace(["\r", "\n"], ' ', $detail));
            $this->line(strtoupper($item['level']).' '.$item['key'].' '.$detail);
        }

        return $result['status'] === 'error' ? self::FAILURE : self::SUCCESS;
    }
}
