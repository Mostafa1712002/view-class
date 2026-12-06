<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use App\Modules\Promotion\Notifications\ClassCapacityExceeded;
use App\Modules\QuestionBanks\Notifications\BankAccessDecided;
use App\Modules\QuestionBanks\Notifications\BankAccessRequested;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Schema;

class AppNotificationChannelTest extends TestCase
{
    public function test_notifications_are_saved_in_the_app_notifications_table(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', Schema::getConnection()->getDatabaseName());

        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('user_id');
            $table->string('type');
            $table->string('title');
            $table->text('body');
            $table->string('color');
            $table->string('action_url')->nullable();
            $table->json('data');
            $table->timestamps();
        });

        $user = new User;
        $user->id = 1;
        $notifications = [
            [new ClassCapacityExceeded('Grade 1', 2, 3), 'promotion_capacity_exceeded', null],
            [new BankAccessRequested(1, 'Question bank', 'School'), 'qb_access_requested', route('admin.question-banks.access-requests')],
            [new BankAccessDecided(1, 'Question bank', true), 'qb_access_decided', route('admin.question-banks.index', ['tab' => 'owner'])],
        ];

        foreach ($notifications as $index => [$notification, $type, $url]) {
            $user->notify($notification);

            $this->assertDatabaseCount('notifications', $index + 1);
            $stored = Notification::where('type', $type)->sole();
            $this->assertSame($user->id, $stored->user_id);
            $this->assertNotEmpty($stored->title);
            $this->assertNotEmpty($stored->body);
            $this->assertSame($url, $stored->action_url);
        }
    }
}
