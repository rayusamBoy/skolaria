<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Activity-log causers are polymorphic and may belong to the central
     * database (for example, an ApiClient) or the tenant database (a User).
     * A foreign key to tenant users therefore makes valid central causers
     * fail when an activity is logged inside a tenant.
     */
    public function up(): void
    {
        if (! Schema::hasTable('activity_log')) {
            return;
        }

        foreach (Schema::getForeignKeys('activity_log') as $foreignKey) {
            if (($foreignKey['columns'] ?? []) === ['causer_id']) {
                Schema::table('activity_log', function ($table) use ($foreignKey) {
                    $table->dropForeign($foreignKey['name']);
                });
            }
        }
    }

    /**
     * Do not restore the invalid constraint on rollback.
     */
    public function down(): void
    {
        //
    }
};
