<?php

declare(strict_types=1);

namespace App\Models;

use App\Utils\Database;
use PDO;

/**
 * Read-only PDO data-access model for predefined complaint categories.
 */
final class CategoryModel
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getConnection();
    }

    /**
     * Retrieve all complaint categories ordered deterministically by ID.
     *
     * @return array<int, array{id: int, name: string, description: string}>
     */
    public function findAll(): array
    {
        $stmt = $this->pdo->query(
            'SELECT id, name, description FROM complaint_categories ORDER BY id ASC'
        );

        $rows = [];
        if ($stmt !== false) {
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $rows[] = self::format($row);
            }
        }

        return $rows;
    }

    /**
     * Find a single complaint category by ID.
     *
     * @return array{id: int, name: string, description: string}|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, name, description FROM complaint_categories WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::format($row) : null;
    }

    /**
     * Check whether a category ID exists in complaint_categories.
     */
    public function exists(int $id): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM complaint_categories WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, name: string, description: string}
     */
    public static function format(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'description' => (string) $row['description'],
        ];
    }
}
