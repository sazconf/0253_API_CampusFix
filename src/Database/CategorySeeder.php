<?php

declare(strict_types=1);

namespace App\Database;

use App\Utils\Database;
use PDO;

/**
 * Idempotent seeder for the six predefined v1.0 complaint categories (SRS Section 6.2).
 */
final class CategorySeeder
{
    /**
     * Exact predefined categories mandated by SRS Section 6.2.
     *
     * @var array<int, array{name: string, description: string}>
     */
    public const PREDEFINED_CATEGORIES = [
        [
            'name' => 'Electrical Problems',
            'description' => 'Lights, switches, power outlets and electrical installations.',
        ],
        [
            'name' => 'Plumbing & Water',
            'description' => 'Leaking pipes, faucets, toilets, drainage and water supply.',
        ],
        [
            'name' => 'Furniture & Fixtures',
            'description' => 'Desks, chairs, doors, windows, cabinets and other fixtures.',
        ],
        [
            'name' => 'Building & Structural',
            'description' => 'Walls, ceilings, floors, roofs and structural damage.',
        ],
        [
            'name' => 'Cleaning & Sanitation',
            'description' => 'Dirty facilities, waste disposal and restroom cleanliness.',
        ],
        [
            'name' => 'IT & Network',
            'description' => 'Campus Wi-Fi, network connections, projectors and shared IT equipment.',
        ],
    ];

    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Insert any missing predefined categories without duplicating existing ones.
     *
     * @return array{inserted: int, skipped: int, total: int}
     */
    public function seed(): array
    {
        return Database::transaction(function (PDO $pdo): array {
            $checkStmt = $pdo->prepare('SELECT id FROM complaint_categories WHERE name = :name LIMIT 1');
            $insertStmt = $pdo->prepare(
                'INSERT INTO complaint_categories (name, description) VALUES (:name, :description)'
            );

            $inserted = 0;
            $skipped = 0;

            foreach (self::PREDEFINED_CATEGORIES as $category) {
                $checkStmt->execute(['name' => $category['name']]);
                if ($checkStmt->fetchColumn() !== false) {
                    $skipped++;
                    continue;
                }

                $insertStmt->execute([
                    'name' => $category['name'],
                    'description' => $category['description'],
                ]);
                $inserted++;
            }

            $countStmt = $pdo->query('SELECT COUNT(*) FROM complaint_categories');
            $total = $countStmt !== false ? (int) $countStmt->fetchColumn() : 0;

            return [
                'inserted' => $inserted,
                'skipped' => $skipped,
                'total' => $total,
            ];
        }, $this->pdo);
    }
}
