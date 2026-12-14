<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-line RFQ module (rfq_type = multi_line).
 *
 * Reuses r_f_q_s / rfq_items / rfq_vendors / quotations / quotation_items so the vendor
 * portal list, search, dashboards and vendor merge keep a single source. Legacy
 * MRF-linked RFQs keep rfq_type = mrf_linked and are untouched.
 */
return new class extends Migration
{
    private const WORKFLOW_STATES = [
        // legacy
        'draft',
        'open',
        'quotation_received',
        'procurement_review',
        'supply_chain_review',
        'approved',
        'rejected',
        'closed',
        // multi-line
        'pending_review',
        'issued',
        'award_pending_approval',
        'awarded',
        'po_created',
        'cancelled',
    ];

    private const LEGACY_WORKFLOW_STATES = [
        'draft',
        'open',
        'quotation_received',
        'procurement_review',
        'supply_chain_review',
        'approved',
        'rejected',
        'closed',
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('r_f_q_s', 'rfq_type')) {
            Schema::table('r_f_q_s', function (Blueprint $table) {
                $table->string('rfq_type', 20)->default('mrf_linked')->after('formatted_id');
                $table->string('department')->nullable()->after('rfq_type');
                $table->string('contract_type')->nullable()->after('department');
                $table->timestamp('quotation_deadline_at')->nullable()->after('deadline');
                $table->timestamp('deadline_notified_at')->nullable()->after('quotation_deadline_at');
                $table->unsignedInteger('version')->default(1)->after('workflow_state');
                $table->timestamp('submitted_at')->nullable();
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->text('rejection_reason')->nullable();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('issued_at')->nullable();
                $table->foreignId('award_submitted_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('award_submitted_at')->nullable();
                $table->foreignId('award_approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('award_approved_at')->nullable();
                $table->text('award_rejection_reason')->nullable();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('cancelled_at')->nullable();
                $table->text('cancellation_reason')->nullable();

                $table->index(['rfq_type', 'workflow_state']);
                $table->index(['rfq_type', 'created_by']);
            });
        }

        if (! Schema::hasColumn('rfq_items', 'line_no')) {
            Schema::table('rfq_items', function (Blueprint $table) {
                $table->unsignedInteger('line_no')->default(1)->after('rfq_id');
                $table->string('line_type', 20)->nullable()->after('line_no'); // material | service
                $table->string('category')->nullable()->after('line_type');
                $table->string('currency', 3)->default('NGN')->after('unit');
                $table->string('award_status', 20)->default('open')->after('specifications'); // open | awarded | no_award
                $table->text('no_award_reason')->nullable()->after('award_status');
            });
        }

        if (! Schema::hasTable('rfq_item_vendors')) {
            Schema::create('rfq_item_vendors', function (Blueprint $table) {
                $table->id();
                $table->foreignId('rfq_item_id')->constrained('rfq_items')->cascadeOnDelete();
                $table->foreignId('vendor_id')->constrained('vendors')->cascadeOnDelete();
                $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
                $table->boolean('added_after_issue')->default(false);
                $table->timestamps();

                $table->unique(['rfq_item_id', 'vendor_id']);
                $table->index('vendor_id');
            });
        }

        if (! Schema::hasColumn('rfq_vendors', 'email_status')) {
            Schema::table('rfq_vendors', function (Blueprint $table) {
                $table->string('email_status', 20)->nullable()->after('responded_at'); // pending | sent | failed
                $table->text('email_error')->nullable()->after('email_status');
                $table->unsignedInteger('send_count')->default(0)->after('email_error');
                $table->timestamp('last_sent_at')->nullable()->after('send_count');
                $table->timestamp('declined_at')->nullable()->after('last_sent_at');
                $table->text('decline_reason')->nullable()->after('declined_at');
                $table->timestamp('reminder_48h_sent_at')->nullable()->after('decline_reason');
                $table->timestamp('reminder_24h_sent_at')->nullable()->after('reminder_48h_sent_at');
            });
        }

        if (! Schema::hasColumn('quotations', 'source')) {
            Schema::table('quotations', function (Blueprint $table) {
                $table->string('source', 20)->default('portal')->after('vendor_name'); // portal | offline
                $table->foreignId('recorded_by')->nullable()->after('source')->constrained('users')->nullOnDelete();
                $table->boolean('is_late')->default(false)->after('recorded_by');
                $table->text('late_reason')->nullable()->after('is_late');
                $table->date('valid_until')->nullable()->after('late_reason');
                $table->json('document')->nullable()->after('valid_until');
            });
        }

        if (! Schema::hasColumn('quotation_items', 'vat_rate')) {
            Schema::table('quotation_items', function (Blueprint $table) {
                $table->string('currency', 3)->nullable()->after('total_price');
                $table->decimal('vat_rate', 5, 2)->default(0)->after('currency');
                $table->decimal('vat_amount', 15, 2)->default(0)->after('vat_rate');
                $table->unsignedInteger('lead_time_days')->nullable()->after('vat_amount');
                $table->text('remarks')->nullable()->after('lead_time_days');
            });
        }

        if (! Schema::hasTable('rfq_awards')) {
            Schema::create('rfq_awards', function (Blueprint $table) {
                $table->id();
                $table->foreignId('rfq_id')->constrained('r_f_q_s')->cascadeOnDelete();
                $table->foreignId('rfq_item_id')->constrained('rfq_items')->cascadeOnDelete();
                $table->foreignId('quotation_id')->constrained('quotations')->cascadeOnDelete();
                $table->foreignId('quotation_item_id')->constrained('quotation_items')->cascadeOnDelete();
                $table->foreignId('vendor_id')->constrained('vendors')->cascadeOnDelete();
                $table->decimal('unit_price', 15, 2);
                $table->decimal('vat_rate', 5, 2)->default(0);
                $table->decimal('total', 15, 2);
                $table->string('currency', 3);
                $table->boolean('is_cheapest')->default(true);
                $table->text('reason')->nullable();
                $table->string('status', 30)->default('pending_approval'); // pending_approval | approved | rejected
                $table->foreignId('awarded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('awarded_at')->nullable();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('mrf_id')->nullable()->constrained('m_r_f_s')->nullOnDelete();
                $table->timestamps();

                $table->index(['rfq_id', 'status']);
                $table->index('vendor_id');
            });
        }

        if (! Schema::hasTable('rfq_revisions')) {
            Schema::create('rfq_revisions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('rfq_id')->constrained('r_f_q_s')->cascadeOnDelete();
                $table->unsignedInteger('version');
                $table->string('action', 30); // submitted | rejected | approved
                $table->json('snapshot')->nullable();
                $table->text('reason')->nullable();
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['rfq_id', 'version']);
            });
        }

        if (! Schema::hasColumn('m_r_f_s', 'source_rfq_id')) {
            Schema::table('m_r_f_s', function (Blueprint $table) {
                $table->foreignId('source_rfq_id')->nullable()->constrained('r_f_q_s')->nullOnDelete();
            });
        }

        $this->replaceWorkflowStateCheck(self::WORKFLOW_STATES);
    }

    public function down(): void
    {
        $this->replaceWorkflowStateCheck(self::LEGACY_WORKFLOW_STATES);

        Schema::table('m_r_f_s', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_rfq_id');
        });

        Schema::dropIfExists('rfq_revisions');
        Schema::dropIfExists('rfq_awards');

        Schema::table('quotation_items', function (Blueprint $table) {
            $table->dropColumn(['currency', 'vat_rate', 'vat_amount', 'lead_time_days', 'remarks']);
        });

        Schema::table('quotations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recorded_by');
            $table->dropColumn(['source', 'is_late', 'late_reason', 'valid_until', 'document']);
        });

        Schema::table('rfq_vendors', function (Blueprint $table) {
            $table->dropColumn([
                'email_status', 'email_error', 'send_count', 'last_sent_at',
                'declined_at', 'decline_reason', 'reminder_48h_sent_at', 'reminder_24h_sent_at',
            ]);
        });

        Schema::dropIfExists('rfq_item_vendors');

        Schema::table('rfq_items', function (Blueprint $table) {
            $table->dropColumn(['line_no', 'line_type', 'category', 'currency', 'award_status', 'no_award_reason']);
        });

        Schema::table('r_f_q_s', function (Blueprint $table) {
            $table->dropIndex(['rfq_type', 'workflow_state']);
            $table->dropIndex(['rfq_type', 'created_by']);
            foreach (['reviewed_by', 'approved_by', 'issued_by', 'award_submitted_by', 'award_approved_by', 'cancelled_by'] as $fk) {
                $table->dropConstrainedForeignId($fk);
            }
            $table->dropColumn([
                'rfq_type', 'department', 'contract_type', 'quotation_deadline_at', 'deadline_notified_at', 'version',
                'submitted_at', 'reviewed_at', 'rejection_reason', 'approved_at', 'issued_at',
                'award_submitted_at', 'award_approved_at', 'award_rejection_reason',
                'cancelled_at', 'cancellation_reason',
            ]);
        });
    }

    /**
     * @param  list<string>  $states
     */
    private function replaceWorkflowStateCheck(array $states): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
            return;
        }

        // Never reject rows that already exist (the live list may differ from this file's).
        $existing = DB::table('r_f_q_s')->whereNotNull('workflow_state')->distinct()->pluck('workflow_state')
            ->map(fn ($s) => (string) $s)->all();
        $states = array_values(array_unique(array_merge($states, $existing)));

        $list = implode(', ', array_map(fn (string $s) => DB::getPdo()->quote($s), $states));

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE r_f_q_s DROP CONSTRAINT IF EXISTS r_f_q_s_workflow_state_check');
            DB::statement("ALTER TABLE r_f_q_s ADD CONSTRAINT r_f_q_s_workflow_state_check CHECK (workflow_state IN ({$list}))");

            return;
        }

        // MySQL 8.0.19+ and MariaDB both support DROP CONSTRAINT (MariaDB has no DROP CHECK).
        // Look the constraint up first instead of swallowing errors.
        $exists = DB::selectOne(
            "SELECT COUNT(*) AS c FROM information_schema.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'r_f_q_s'
               AND CONSTRAINT_NAME = 'r_f_q_s_workflow_state_check'"
        );
        if ((int) ($exists->c ?? 0) > 0) {
            DB::statement('ALTER TABLE r_f_q_s DROP CONSTRAINT r_f_q_s_workflow_state_check');
        }
        DB::statement("ALTER TABLE r_f_q_s ADD CONSTRAINT r_f_q_s_workflow_state_check CHECK (workflow_state IN ({$list}))");
    }
};
