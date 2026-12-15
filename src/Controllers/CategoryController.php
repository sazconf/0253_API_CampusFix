<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\CategoryModel;
use App\Utils\Request;
use App\Utils\Response;

/**
 * Exposes read-only complaint category retrieval for authenticated roles.
 */
final class CategoryController
{
    private CategoryModel $categories;

    public function __construct(?CategoryModel $categories = null)
    {
        $this->categories = $categories ?? new CategoryModel();
    }

    public function index(Request $request): Response
    {
        $items = $this->categories->findAll();

        return Response::success($items, 'Complaint categories retrieved successfully.', 200);
    }
}
