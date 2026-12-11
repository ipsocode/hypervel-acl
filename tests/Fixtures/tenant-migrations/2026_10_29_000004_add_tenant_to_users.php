<?php

declare(strict_types=1);

use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;

// The workbench user's home tenant, which its tenantKey() reads, and the partition column, which a user row may carry too:
// the framework then keeps the user in that tenant only.
return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('home_tenant')->nullable();
            $table->string('tenant')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['home_tenant', 'tenant']));
    }
};
