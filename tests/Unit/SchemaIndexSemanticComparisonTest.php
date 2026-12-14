<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Tests\Unit;

use Infocyph\DBLayer\Schema\SchemaIndexSemanticComparison;

it('does not equate unknown required evidence with a matching native index', function (): void {
    $member = [
        'index' => 'example',
        'ordinal' => 1,
        'column' => 'id',
        'unique' => true,
        'primary' => false,
        'included' => false,
        'partial' => false,
        'usable' => null,
        'prefixLength' => null,
        'collation' => 'BINARY',
        'collationNamespace' => null,
        'columnCollation' => 'BINARY',
        'columnCollationNamespace' => null,
        'descending' => false,
        'nullsFirst' => null,
        'origin' => 'c',
        'method' => 'btree',
        'operatorClass' => null,
        'operatorClassNamespace' => null,
        'defaultOperatorClass' => null,
        'nullsNotDistinct' => false,
        'visible' => null,
        'ignoreDuplicateKey' => null,
        'immediate' => null,
        'exclusion' => null,
        'collationMatchesColumn' => true,
        'operatorClassMatchesColumnType' => null,
        'storageEngine' => null,
        'uniqueChecks' => null,
        'columnNotNull' => true,
    ];
    expect(SchemaIndexSemanticComparison::index('sqlite', [$member], 'example', ['id'], true))->toBe([
        'status' => 'equivalent', 'differences' => [],
    ]);
    $unknown = array_replace($member, ['collationMatchesColumn' => null]);
    expect(SchemaIndexSemanticComparison::index('sqlite', [$unknown], 'example', ['id'], true))->toBe([
        'status' => 'unsupported',
        'differences' => [[
            'attribute' => 'collationMatchesColumn', 'ordinal' => 1, 'reason' => 'unsupported', 'expected' => true, 'actual' => null,
        ]],
    ]);
    expect(SchemaIndexSemanticComparison::index('sqlite', [$unknown], 'example', ['other'], true)['status'])->toBe('mismatch')
        ->and(SchemaIndexSemanticComparison::index('sqlite', [$member, $member], 'example', ['id'], true)['status'])->toBe('unsupported')
        ->and(SchemaIndexSemanticComparison::index('sqlite', [array_replace($member, ['ordinal' => 2])], 'example', ['id'], true)['status'])->toBe('unsupported');
});
