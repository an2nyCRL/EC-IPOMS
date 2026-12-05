<?php
declare(strict_types=1);
namespace Eclissi\Core;

/** Bounded, explicit paging. SQL fragments are internal constants, never request values. */
final class Page {
    public static function query(Database $db, string $select, string $from, string $where, array $params, string $order, array $filters): array {
        $page = Input::integer($filters['page'] ?? 0, 0, 100000);
        $size = Input::integer($filters['page_size'] ?? 50, 1, 100);
        $suffix = $from . ($where !== '' ? ' WHERE ' . $where : '');
        $total = (int) $db->one('SELECT COUNT(*) AS n ' . $suffix, $params)['n'];
        $rows = $db->rows('SELECT ' . $select . ' ' . $suffix . ' ORDER BY ' . $order . ' LIMIT ' . $size . ' OFFSET ' . ($page * $size), $params);
        return ['items' => $rows, 'page' => $page, 'page_size' => $size, 'total' => $total, 'has_more' => ($page + 1) * $size < $total];
    }
}
