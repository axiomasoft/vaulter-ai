<?php

declare(strict_types=1);

use Vaulter\Ai\Core\Workspace\ContextAssembler;

test('context assembler preserves priority order and enforces dual byte/token budget', function (): void {
    $assembler = new ContextAssembler();
    $result = $assembler->assemble([
        'host_policy' => 'Всегда отвечай на русском языке и сохраняй точность данных.',
        'pinned_rules' => ['Сохраняй суммы без округления', 'Деловой стиль'],
        'confirmed_summary' => 'Согласован срок оплаты до 25 мая.',
        'document_context' => str_repeat('Абзац договора о поставке оборудования и расчётах. ', 120),
        'selection_text' => 'Сумма договора составляет 100 000 руб.',
        'recent_turns' => [
            ['role' => 'user', 'content' => 'Старый вопрос 1 '.str_repeat('а', 1500)],
            ['role' => 'assistant', 'content' => 'Предлагаю увеличить сумму до 200 000 руб.', 'proposal_status' => 'rejected'],
            ['role' => 'user', 'content' => 'Проверь срок оплаты в пункте 2.'],
        ],
        'max_bytes' => 2400,
        'max_tokens' => 800,
    ]);

    expect($result['sections']['host_policy'])->toContain('русском языке')
        ->and($result['sections']['pinned_rules'])->toBe(['Сохраняй суммы без округления', 'Деловой стиль'])
        ->and($result['sections']['document_context'])->toContain('Абзац договора')
        ->and($result['sections']['confirmed_summary'])->toBeNull()
        ->and($result['coverage']['truncated'])->toBeTrue()
        ->and($result['coverage']['byte_size'])->toBeLessThanOrEqual(2400)
        ->and($result['coverage']['estimated_tokens'])->toBeLessThanOrEqual(800);

    $joined = implode("\n", array_column($result['messages'], 'content'));
    if (str_contains($joined, '200 000')) {
        expect($joined)->toContain('Отклонённое предложение');
    }
});

test('context assembler marks rejected proposals explicitly so they are not treated as document truth', function (): void {
    $assembler = new ContextAssembler();
    $result = $assembler->assemble([
        'recent_turns' => [
            ['role' => 'assistant', 'content' => 'Изменил цену на 999 999 руб.', 'proposal_status' => 'rejected'],
            ['role' => 'user', 'content' => 'Оставь исходную цену.'],
        ],
    ]);

    expect($result['messages'])->toHaveCount(2)
        ->and($result['messages'][0]['content'])->toStartWith('[Отклонённое предложение — не является частью документа]:')
        ->and($result['messages'][1]['content'])->toBe('Оставь исходную цену.')
        ->and($result['coverage']['truncated'])->toBeFalse();
});

test('tiny byte and token caps remain hard limits for multibyte text', function (): void {
    foreach ([[0, 0], [1, 1], [6, 2], [25, 4]] as [$bytes, $tokens]) {
        $result = (new ContextAssembler())->assemble([
            'host_policy' => str_repeat('Я🙂', 20),
            'max_bytes' => $bytes,
            'max_tokens' => $tokens,
        ]);
        expect(mb_check_encoding($result['sections']['host_policy'], 'UTF-8'))->toBeTrue()
            ->and($result['coverage']['byte_size'])->toBeLessThanOrEqual($bytes)
            ->and($result['coverage']['estimated_tokens'])->toBeLessThanOrEqual($tokens);
    }
});
