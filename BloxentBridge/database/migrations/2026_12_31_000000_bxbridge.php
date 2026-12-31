<?php

use App\Models\NotificationTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array LETTERS = [
        'bxbridge_ready' => ['Your server {{ $name }} is ready', "Your server **{{ \$name }}** is running{{ \$address ? ' at '.\$address : '' }}. On its page you start and stop it, see how much it uses, and open the panel.", 'Open the server', 'Tell me when a server is ready'],
        'bxbridge_ending' => ['Your server {{ $name }} will be deleted', "The service of **{{ \$name }}** has ended, so the server is switched off. On **{{ \$day }}** it is deleted with everything on it.\n\nIf you want to keep it or need your files, write to us before that day.", 'See the service', 'Tell me before a server is deleted'],
    ];

    public function up(): void
    {
        // The words first: a shop with other columns stops here, before a table is made.
        foreach (self::LETTERS as $key => [$subject, $body, $button, $ask]) {
            NotificationTemplate::firstOrNew(['key' => $key])->forceFill(['subject' => $subject, 'body' => "# $subject\n\n$body\n\n<div class=\"action\">\n<a class=\"button button-blue\" href=\"{{ \$url }}\">\n$button\n</a>\n</div>", 'enabled' => true, 'mail_enabled' => $key === 'bxbridge_ending' ? 'force' : 'choice_on', 'in_app_enabled' => 'choice_on', 'in_app_title' => $subject, 'in_app_body' => $button, 'in_app_url' => '{{ $url }}', 'edit_preference_message' => $ask])->save();
        }
        Schema::create('ext_bxbridge_links', function (Blueprint $table): void {
            $table->id();
            // The number stays when the service is deleted: it is the name of the server in the panel.
            $table->unsignedBigInteger('number')->unique();
            $table->foreignId('service_id')->nullable()->constrained('services')->nullOnDelete();
            $table->foreignId('server_id')->nullable()->constrained('extensions')->nullOnDelete();
            $table->string('state', 12)->index();
            $table->string('was', 12)->nullable();
            // What was sold, and what the panel has of it.
            $table->json('what');
            $table->json('there')->nullable();
            $table->boolean('held')->default(false);
            $table->boolean('held_there')->default(false);
            $table->boolean('sized')->default(true);
            $table->unsignedBigInteger('owner')->nullable();
            $table->boolean('settled')->default(false);
            $table->string('note', 40)->nullable();
            $table->string('said', 400)->nullable();
            $table->unsignedSmallInteger('tries')->default(0);
            $table->string('told', 12)->nullable();
            $table->dateTime('next_at')->nullable()->index();
            $table->dateTime('ends_at')->nullable();
            $table->dateTime('seen_at')->nullable();
            $table->dateTime('paid_at')->nullable()->index();
            $table->timestamps();
        });
        Schema::create('ext_bxbridge_tickets', function (Blueprint $table): void {
            $table->char('mark', 64)->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('path', 100);
            $table->unsignedBigInteger('ends')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_bxbridge_tickets');
        Schema::dropIfExists('ext_bxbridge_links');
        NotificationTemplate::whereIn('key', array_keys(self::LETTERS))->delete();
    }
};
