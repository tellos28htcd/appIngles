<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lista de espera con aceptación: al liberarse un lugar se le ofrece al primero de la lista (lugar apartado); tiene los
 * minutos de Mi Instituto (máx. 10) para aceptarlo o rechazarlo. Fuera del horario de la escuela la oferta espera a la
 * primera hora del panel. Avisos por push web (PWA), correo y en el sistema; push_subscriptions guarda cada celular.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->unsignedTinyInteger('waitlist_offer_minutes')->default(10)->after('access_expiry_days');
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->timestamp('offer_opens_at')->nullable()->after('is_waitlist');
            $table->timestamp('offer_expires_at')->nullable()->after('offer_opens_at');
            $table->timestamp('offer_notified_at')->nullable()->after('offer_expires_at');
            $table->string('offer_token', 64)->nullable()->unique()->after('offer_notified_at');
            $table->index('offer_expires_at');
        });

        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->nullable()->constrained()->cascadeOnDelete();
            $table->morphs('subscribable', 'push_subscriptions_subscribable_morph_idx');
            $table->string('endpoint', 1024)->charset('ascii')->unique();
            $table->string('public_key')->nullable();
            $table->string('auth_token')->nullable();
            $table->string('content_encoding')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_subscriptions');

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropIndex(['offer_expires_at']);
            $table->dropUnique(['offer_token']);
            $table->dropColumn(['offer_opens_at', 'offer_expires_at', 'offer_notified_at', 'offer_token']);
        });

        Schema::table('schools', function (Blueprint $table) {
            $table->dropColumn('waitlist_offer_minutes');
        });
    }
};
