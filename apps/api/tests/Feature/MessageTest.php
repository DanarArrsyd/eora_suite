<?php

declare(strict_types=1);

use App\Platform\Approvals\Approvals;
use App\Platform\Exceptions\DomainProblem;
use App\Platform\Exceptions\ProblemDetails;
use App\Platform\Messages\Message;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/*
 * A14 PR-2 (doc 56 T-2, D-170): problems and bell messages carry a key and values beside the English text.
 */

/** @return array{messages: array<string, array{title?: string, text: string}>, terms: array<string, array<string, string>>} */
function messageCatalogue(): array
{
    return json_decode((string) file_get_contents(resource_path('messages/en.json')), true, flags: JSON_THROW_ON_ERROR);
}

it('every key the code names exists and gets exactly the values its sentence uses', function () {
    $messages = messageCatalogue()['messages'];
    $seen = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $code = (string) file_get_contents($file->getPathname());
        // a literal key with its literal list of values
        preg_match_all("/Message::of\\('([\\w.]+)'(?:, \\[((?:[^\\[\\]]|\\[[^\\[\\]]*\\])*)\\])?\\)/", $code, $calls, PREG_SET_ORDER);
        foreach ($calls as $call) {
            expect(isset($messages[$call[1]]))->toBeTrue("{$call[1]} in {$file->getFilename()} is not in en.json");
            $entry = $messages[$call[1]];
            preg_match_all('/\{(\w+)/', ($entry['title'] ?? '').$entry['text'], $wanted);
            preg_match_all("/'(\\w+)' =>/", $call[2] ?? '', $given);
            expect(array_values(array_unique($given[1])))->toEqualCanonicalizing(array_values(array_unique($wanted[1])), "{$call[1]} in {$file->getFilename()}");
        }
        preg_match_all("/'([a-zA-Z]+\\.[a-zA-Z]+)'/", $code, $named);
        $seen = [...$seen, ...$named[1]];
    }
    // the outcome of an approval or a review completes these keys at run time
    $unused = array_filter(array_keys($messages), fn (string $k) => ! in_array($k, $seen, true)
        && preg_match('/^inbox\.(approved|returned|rejected|unplannedAccepted|unplannedCorrection)(Because|Note)?$/', $k) !== 1);
    expect(array_values($unused))->toBe([]);
});

it('a problem has the English text it always had, and its key and values', function () {
    $e = DomainProblem::because(409, 'INVALID_STATE_TRANSITION', Message::of('issue.notReleased', ['workOrder' => 'WO-1', 'status' => 'IN_PROGRESS']));
    $body = ProblemDetails::render($e, false)->getData(true);

    expect($body)->toMatchArray(['code' => 'INVALID_STATE_TRANSITION', 'title' => 'Work order not released',
        'detail' => 'Material is issued to a released work order; WO-1 is in progress.',
        'message' => ['key' => 'issue.notReleased', 'params' => ['workOrder' => 'WO-1', 'status' => 'IN_PROGRESS']]]);
    // one without a key stays as it is
    expect(ProblemDetails::render(new DomainProblem(409, 'OTHER_CASE', 'Title', 'Detail'), false)->getData(true))->not->toHaveKey('message');
});

it('field errors stay strings, each with its key beside it: ours, a rule, a known sentence, or none', function () {
    $ours = ValidationException::withMessages(['qty' => Message::of('qc.onlyThere', ['qty' => '5', 'unit' => 'PCS']), 'itemId' => 'Unknown item.', 'code' => ['Taken.']]);
    $body = ProblemDetails::render($ours, false)->getData(true);
    expect($body['errors'])->toBe(['qty' => ['Only 5 PCS is there.'], 'itemId' => ['Unknown item.'], 'code' => ['Taken.']])
        ->and($body['errorMessages'])->toBe([
            'qty' => [['key' => 'qc.onlyThere', 'params' => ['qty' => '5', 'unit' => 'PCS']]],
            'itemId' => [['key' => 'item.unknown', 'params' => []]],
            'code' => [null],
        ]);

    $rules = Validator::make(['name' => str_repeat('x', 61)], ['name' => 'string|max:60', 'plantId' => 'required|uuid']);
    $body = ProblemDetails::render(new ValidationException($rules), false)->getData(true);
    expect($body['errorMessages'])->toBe(['name' => [['key' => 'rule.maxText', 'params' => ['limit' => '60']]], 'plantId' => [['key' => 'rule.required', 'params' => []]]]);

    // a limit says what it counts: characters, entries of a list, or the number itself
    $rules = Validator::make(['reason' => 'ab', 'lines' => [], 'qty' => '0.5', 'n' => 9], ['reason' => 'string|min:3', 'lines' => 'array|min:1', 'qty' => 'numeric|min:1', 'n' => 'integer|max:5']);
    $body = ProblemDetails::render(new ValidationException($rules), false)->getData(true);
    expect(array_map(static fn (array $m) => $m[0]['key'], $body['errorMessages']))->toBe(['reason' => 'rule.minText', 'lines' => 'rule.minList', 'qty' => 'rule.min', 'n' => 'rule.max']);
});

it('has words for every kind of document that is approved', function () {
    expect(array_keys(messageCatalogue()['terms']['approvalKind']))->toEqualCanonicalizing(Approvals::kinds());
});

it('never leaks an internal error through the message', function () {
    $body = ProblemDetails::render(new RuntimeException('secret internal detail'), false);
    expect($body->getContent())->not->toContain('secret')->and($body->getData(true)['message']['key'])->toBe('problem.internal');
});

it('a bell message fits its columns whatever the values; too long ones travel in English only', function () {
    [$title, $body, $key, $params] = Message::of('inbox.rejectedBecause', ['document' => str_repeat('D', 300), 'person' => 'Budi', 'kind' => 'reversal', 'reason' => 'Salah rak'])->inbox();
    expect(mb_strlen($title))->toBe(200)->and($body)->toBe('Budi rejected your reversal. Reason: Salah rak')->and($key)->toBe('inbox.rejectedBecause')
        ->and(json_decode((string) $params, true))->toMatchArray(['kind' => 'reversal', 'reason' => 'Salah rak']);
    expect(Message::of('inbox.rejectedBecause', ['document' => 'X', 'person' => 'Budi', 'kind' => 'reversal', 'reason' => str_repeat('panjang ', 600)])->inbox())
        ->sequence(fn ($t) => $t->toBe('Rejected: X'), fn ($b) => $b->toHaveLength(1000), fn ($k) => $k->toBeNull(), fn ($p) => $p->toBeNull());
});
