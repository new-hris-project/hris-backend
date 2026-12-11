<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Mass Salary Changes (the user, 11-12-2026): one SK for more than one employee with the same dates and description. The
// header is one row of transactions (no employee), the employees of the SK are in transaction_employees and every amount
// is a transaction line with its employee. The SK number and the dates are stored once, in the header.
return new class extends Migration
{
    protected $connection = 'hris_owner';

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $db->statement('CREATE TABLE transaction_employees (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            transaction_id BIGINT UNSIGNED NOT NULL,
            employee_id BIGINT UNSIGNED NOT NULL,
            created_at DATETIME(3) NOT NULL,
            created_by BIGINT UNSIGNED NULL,
            UNIQUE KEY transaction_employees_unique (transaction_id, employee_id),
            KEY transaction_employees_employee (employee_id),
            CONSTRAINT transaction_employees_transaction FOREIGN KEY (transaction_id) REFERENCES transactions (id),
            CONSTRAINT transaction_employees_employee_fk FOREIGN KEY (employee_id) REFERENCES employees (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $db->statement('ALTER TABLE transaction_lines ADD COLUMN employee_id BIGINT UNSIGNED NULL AFTER transaction_id, ADD KEY transaction_lines_employee (employee_id)');
    }

    public function down(): void
    {
        $db = DB::connection($this->connection);
        $db->statement('ALTER TABLE transaction_lines DROP KEY transaction_lines_employee, DROP COLUMN employee_id');
        $db->statement('DROP TABLE transaction_employees');
    }
};
