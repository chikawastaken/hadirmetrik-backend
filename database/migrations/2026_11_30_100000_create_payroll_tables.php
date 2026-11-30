<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Payroll periods, frozen salary statements, components, and publication log.
     * References: docs/architecture.md §6.4, ADR 0012.
     */
    public function up(): void
    {
        Schema::create('payroll_periods', function (Blueprint $table) {
            $table->id();
            $table->string('period', 7)->unique();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->date('pay_date');
            $table->string('status', 16)->default('draft');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('salary_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_period_id')->constrained('payroll_periods')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('employee_compensation_id')->constrained('employee_compensations')->restrictOnDelete();
            $table->unsignedSmallInteger('version')->default(1);
            $table->foreignId('supersedes_statement_id')->nullable()->unique()->constrained('salary_statements')->restrictOnDelete();
            $table->string('currency', 3)->default('IDR');
            $table->decimal('total_earnings', 15, 2)->default(0);
            $table->decimal('total_deductions', 15, 2)->default(0);
            $table->decimal('net_salary', 15, 2)->default(0);
            $table->string('status', 16)->default('draft');
            $table->json('flags')->default('[]');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();

            $table->index(['payroll_period_id', 'status']);
        });

        Schema::create('salary_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('salary_statement_id')->constrained('salary_statements')->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('code', 32);
            $table->string('label', 100);
            $table->text('explanation')->nullable();
            $table->decimal('quantity', 8, 2)->nullable();
            $table->decimal('rate', 15, 2)->nullable();
            $table->decimal('amount', 15, 2);
            $table->string('source', 16);
            $table->string('source_ref', 64)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestampsTz();

            $table->unique(['salary_statement_id', 'code', 'source_ref'], 'salary_components_statement_code_ref_unique');
            $table->index(['salary_statement_id', 'sort_order']);
        });

        Schema::create('salary_publication_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_period_id')->constrained('payroll_periods')->restrictOnDelete();
            $table->foreignId('salary_statement_id')->nullable()->constrained('salary_statements')->restrictOnDelete();
            $table->string('action', 32);
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->integer('statement_count')->nullable();
            $table->string('idempotency_key', 36)->nullable()->unique();
            $table->timestampTz('recorded_at')->useCurrent();
        });

        if (in_array(DB::getDriverName(), ['sqlite', 'pgsql'], true)) {
            DB::statement(
                "CREATE UNIQUE INDEX one_live_statement
                 ON salary_statements (employee_id, payroll_period_id)
                 WHERE status NOT IN ('superseded', 'cancelled')"
            );
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['sqlite', 'pgsql'], true)) {
            DB::statement('DROP INDEX IF EXISTS one_live_statement');
        }

        Schema::dropIfExists('salary_publication_events');
        Schema::dropIfExists('salary_components');
        Schema::dropIfExists('salary_statements');
        Schema::dropIfExists('payroll_periods');
    }
};
