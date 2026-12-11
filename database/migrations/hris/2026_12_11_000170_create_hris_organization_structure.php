<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// full-api (11-12-2026): the organization structure moves into HRIS (owner: the HRIS team). The tables keep their old names
// and columns (hr_master_2026.mst_struktur_organisasi*, hr_transaksi_2026.trn_struktur_organisasi*, trn_so_change_request*)
// so ids stay the same when the data is moved. Foreign keys only between these tables; NIK and job level group codes are
// checked by HRIS (no key to the old copy tables). Schema builder only, so the same migration works on PostgreSQL later.
return new class extends Migration
{
    protected $connection = 'hris_owner';

    public function up(): void
    {
        $s = Schema::connection($this->connection);

        $s->create('mst_struktur_organisasi', function (Blueprint $t) {
            $t->id();
            $t->text('nama')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
        });

        $s->create('mst_struktur_organisasi_detail', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_so')->nullable()->index('so_detail_so');
            $t->unsignedBigInteger('id_trn_posisi')->index('so_detail_position'); // the old hr_transaksi_2026.trn_posisi id
            $t->string('alias', 100)->nullable()->comment('Only for coordinated');
            $t->string('kode_group_tingkat_jabatan', 5)->index('so_detail_job_level_group');
            $t->boolean('allow_request_ptk')->default(false);
            $t->date('start_date');
            $t->date('end_date')->nullable();
            $t->unsignedBigInteger('id_so_detail')->nullable()->index('so_detail_parent');
            $t->integer('budget')->default(1);
            $t->integer('layer')->default(1);
            $t->integer('horizontal')->default(1);
            $t->dateTime('created_at')->nullable();
            $t->string('created_by', 10)->nullable();
            $t->dateTime('updated_at')->nullable();
            $t->string('updated_by', 10)->nullable();
            $t->foreign('id_so', 'so_detail_so_fk')->references('id')->on('mst_struktur_organisasi')->cascadeOnUpdate();
        });

        $s->create('trn_struktur_organisasi', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_so_detail')->index('trn_so_detail');
            $t->string('nik', 10)->index('trn_so_nik');
            $t->date('start_date');
            $t->date('end_date')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
            $t->string('created_by', 10)->nullable();
            $t->string('updated_by', 10)->nullable();
            $t->foreign('id_so_detail', 'trn_so_detail_fk')->references('id')->on('mst_struktur_organisasi_detail')->cascadeOnUpdate();
        });

        $s->create('trn_struktur_organisasi_coordinated', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_so_detail_parent')->index('so_coordinated_parent');
            $t->unsignedBigInteger('id_so_detail_child')->index('so_coordinated_child');
            $t->date('start_date');
            $t->date('end_date')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
            $t->string('created_by', 10)->nullable();
            $t->string('updated_by', 10)->nullable();
            $t->foreign('id_so_detail_parent', 'so_coordinated_parent_fk')->references('id')->on('mst_struktur_organisasi_detail')->cascadeOnUpdate();
            $t->foreign('id_so_detail_child', 'so_coordinated_child_fk')->references('id')->on('mst_struktur_organisasi_detail')->cascadeOnUpdate();
        });

        $s->create('trn_so_change_request', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_so')->index('so_cr_so');
            $t->enum('status', ['Open', 'Verified', 'Approved', 'Rejected', 'Canceled'])->nullable();
            foreach (['verified', 'rejected', 'canceled', 'approved'] as $step) {
                $t->dateTime($step.'_at')->nullable();
                $t->string($step.'_by', 10)->nullable();
                if ($step === 'rejected' || $step === 'canceled') {
                    $t->text($step.'_reason')->nullable();
                }
            }
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
            $t->string('created_by', 10)->nullable();
            $t->string('updated_by', 10)->nullable();
            $t->foreign('id_so', 'so_cr_so_fk')->references('id')->on('mst_struktur_organisasi')->cascadeOnUpdate();
        });

        $s->create('trn_so_change_request_approval', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_trn_so_cr')->index('so_cr_approval_cr');
            $t->string('nik', 10)->index('so_cr_approval_nik');
            $t->integer('level');
            $t->dateTime('approved_at')->nullable();
            $t->string('approved_by', 10)->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
            $t->string('created_by', 10)->nullable();
            $t->string('updated_by', 10)->nullable();
            $t->foreign('id_trn_so_cr', 'so_cr_approval_cr_fk')->references('id')->on('trn_so_change_request')->cascadeOnUpdate();
        });

        $s->create('trn_so_change_request_so_detail', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_so_detail')->nullable()->index('so_cr_detail_detail');
            $t->unsignedBigInteger('id_trn_so_cr')->index('so_cr_detail_cr');
            $t->enum('type', ['Create', 'Update', 'Delete']);
            $t->text('payload');
            $t->dateTime('created_at')->nullable();
            $t->string('created_by', 10)->nullable();
            $t->foreign('id_so_detail', 'so_cr_detail_detail_fk')->references('id')->on('mst_struktur_organisasi_detail')->cascadeOnUpdate();
            $t->foreign('id_trn_so_cr', 'so_cr_detail_cr_fk')->references('id')->on('trn_so_change_request')->cascadeOnUpdate();
        });

        $s->create('trn_so_change_request_trn_people', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_trn_so_cr')->index('so_cr_people_cr');
            $t->enum('type', ['Create', 'Update', 'Delete']);
            $t->text('payload');
            $t->dateTime('created_at')->nullable();
            $t->string('created_by', 10)->nullable();
            $t->foreign('id_trn_so_cr', 'so_cr_people_cr_fk')->references('id')->on('trn_so_change_request')->cascadeOnUpdate();
        });
    }

    public function down(): void
    {
        $s = Schema::connection($this->connection);
        foreach (['trn_so_change_request_trn_people', 'trn_so_change_request_so_detail', 'trn_so_change_request_approval', 'trn_so_change_request',
            'trn_struktur_organisasi_coordinated', 'trn_struktur_organisasi', 'mst_struktur_organisasi_detail', 'mst_struktur_organisasi'] as $table) {
            $s->dropIfExists($table);
        }
    }
};
