<?php

namespace App\Services\Hris;

use Illuminate\Validation\ValidationException;

/**
 * The checks of the development records that the schema cannot say: one appraisal result per employee per year, a
 * training that ends after it starts and a score from 0 to 100 (final test before production, 10-12-2026).
 */
class DevelopmentRecords
{
    public const APPRAISAL = '/performance_appraisal';

    public const PLAN = '/training_plan';

    public const HISTORY = '/training_record';

    /**
     * @param  callable(string $year): bool  $yearTaken  whether the employee already has another appraisal result for the year
     * @param  (callable(int $id): ?string)|null  $planStatus  the status of the training plan with that id (null: none)
     *
     * @throws ValidationException
     */
    public static function check(string $collection, array $data, callable $yearTaken, ?callable $planStatus = null): void
    {
        $errors = [];
        $num = fn (string $k) => ($data[$k] ?? '') === '' ? null : (float) $data[$k];
        $max = (int) now(config('app.display_timezone', 'Asia/Jakarta'))->format('Y') + 1;
        if ($collection === self::APPRAISAL) {
            $year = (string) ($data['year'] ?? '');
            if (preg_match('/^\d{4}$/', $year) !== 1 || (int) $year < 2000 || (int) $year > $max) {
                $errors['year'][] = "Use a year from 2000 to $max.";
            } elseif ($yearTaken($year)) {
                $errors['year'][] = "This employee already has an appraisal result for $year.";
            }
        } elseif ($collection === self::PLAN) {
            if (($data['start_date'] ?? '') !== '' && ($data['end_date'] ?? '') !== '' && $data['end_date'] < $data['start_date']) {
                $errors['end_date'][] = 'The end date is before the start date.';
            }
            $p = $num('participants');
            if ($p !== null && ($p < 1 || floor($p) !== $p)) {
                $errors['participants'][] = 'Use a whole number of 1 or more.';
            }
        } elseif ($collection === self::HISTORY) {
            if (($data['certificate_expiry'] ?? '') !== '' && ($data['training_date'] ?? '') !== '' && $data['certificate_expiry'] < $data['training_date']) {
                $errors['certificate_expiry'][] = 'The certificate expires before the training date.';
            }
            $s = $num('score');
            if ($s !== null && ($s < 0 || $s > 100)) {
                $errors['score'][] = 'Use a score from 0 to 100.';
            }
            $h = $num('hours');
            if ($h !== null && $h < 0) {
                $errors['hours'][] = 'Use 0 or more hours.';
            }
            // the training plan the history belongs to: an approved or closed one (QA A6, the user 11-12-2026); empty = none
            $plan = trim((string) ($data['plan_no'] ?? ''));
            if ($plan !== '' && $planStatus !== null && (preg_match('/^\d{1,10}$/', $plan) !== 1 || ! in_array($planStatus((int) $plan), ['Approved', 'Closed'], true))) {
                $errors['plan_no'][] = 'Pick an approved or closed training plan.';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
