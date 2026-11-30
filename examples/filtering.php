<?php

// examples/filtering.php

declare(strict_types=1);

use Infocyph\DBLayer\DB;
use Infocyph\DBLayer\Query\QueryBuilder;

require __DIR__ . '/bootstrap.php';

$writeDump = static function (mixed $value): void {
    $encoded = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

    fwrite(STDOUT, ($encoded === false ? '[unserializable]' : $encoded) . PHP_EOL);
};

$search = $_GET['search'] ?? null;
$role = $_GET['role'] ?? null;
if (($search !== null && !is_string($search)) || ($role !== null && !is_string($role))) {
    throw new InvalidArgumentException('Search and role filters must be strings.');
}

$filters = [
    'search' => $search,
    'activeOnly' => isset($_GET['only_active']),
    'role' => $role,
];

// Base query
$query = DB::table('users')
  ->select(['id', 'name', 'email', 'role', 'active'])
  ->whereNull('deleted_at');

// Conditionally add "active" filter
$query = $query->when(
    $filters['activeOnly'],
    static function (QueryBuilder $q): void {
        $q->where('active', '=', 1);
    },
);

// Conditionally add "role" filter
$query = $query->when(
    $filters['role'] !== null,
    static function (QueryBuilder $q) use ($filters): void {
        $q->where('role', '=', $filters['role']);
    },
);

// Conditionally add full-text-ish search on name/email
$query = $query->when(
    isset($filters['search']) && $filters['search'] !== '',
    static function (QueryBuilder $q) use ($filters): void {
        $term = '%' . ($filters['search'] ?? '') . '%';

        $q->where(function (QueryBuilder $inner) use ($term): void {
            $inner
              ->where('name', 'like', $term)
              ->orWhere('email', 'like', $term);
        });
    },
);

// Final ordering + pagination
$users = $query
  ->orderBy('id', 'desc')
  ->forPage(page: 1, perPage: 20)
  ->get();

$writeDump($users);
