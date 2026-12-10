<?php

namespace App\Http\Controllers\Hris\Bridge;

use App\Http\Controllers\Controller;
use App\Services\Hris\Bridge\EssFaceCard;
use Illuminate\Http\Request;

/**
 * The Face Card of mobile ESS (the user, 10-12-2026), the same data as the HRIS report Facecard. The logged-in employee is the
 * NIK of the ESS login (BridgeToken :ess). Answers in the ESS shape {success, message, data}.
 *
 * GET hris-ess/facecard?part=employees|job_history|education|experience|pa|pdr  the rows of everyone the employee may see
 * GET hris-ess/facecard?nik=X                                                     every part of one person (403 when not allowed)
 * GET hris-ess/facecard?part=sizes                                                the bytes of each part, for the offline download screen
 */
class EssFaceCardController extends Controller
{
    public function show(Request $request)
    {
        $v = validator($request->query(), [
            'part' => ['nullable', 'string', 'in:'.implode(',', [...EssFaceCard::PARTS, 'sizes'])],
            'nik' => ['nullable', 'string', 'max:30'],
        ]);
        if ($v->fails() || (! $request->filled('part') && ! $request->filled('nik'))) {
            return $this->answer(false, $v->fails() ? $v->errors()->first() : 'Give part or nik.', [], 422);
        }
        $card = new EssFaceCard($request->attributes->get('hris_employee'));
        $part = (string) $request->query('part', '');

        if ($request->filled('nik')) {
            $person = $card->person((string) $request->query('nik'));
            if (! $person) {
                return $this->answer(false, 'This employee is not in your team.', [], 403);
            }
            $one = [(int) $person->id => $person];
            if ($part === 'sizes') {
                return $this->answer(false, 'Sizes are for the whole list.', [], 422);
            }
            if ($part !== '') {
                return $this->answer(true, 'OK', $card->rows($part, $one));
            }
            $data = [];
            foreach (EssFaceCard::PARTS as $p) {
                $data[$p] = $card->rows($p, $one);
            }
            $data['employee'] = $data['employees'][0] ?? null;
            unset($data['employees']);

            return $this->answer(true, 'OK', $data);
        }

        $people = $card->people();
        if ($part === 'sizes') {
            return $this->answer(true, 'OK', array_map(fn ($p) => strlen(json_encode($card->rows($p, $people))), array_combine(EssFaceCard::PARTS, EssFaceCard::PARTS)));
        }

        return $this->answer(true, 'OK', $card->rows($part, $people));
    }

    private function answer(bool $ok, string $message, mixed $data, int $status = 200)
    {
        return response()->json(['success' => $ok, 'message' => $message, 'data' => $data], $status, ['Cache-Control' => 'no-store']);
    }
}
