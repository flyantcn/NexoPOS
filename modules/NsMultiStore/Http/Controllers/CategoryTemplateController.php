<?php

namespace Modules\NsMultiStore\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\NsMultiStore\Services\CategoryTemplateService;

class CategoryTemplateController extends Controller
{
    private const PERMISSION = 'nexopos.import.category-templates';

    public function __construct(
        protected CategoryTemplateService $templateService
    ) {
        // ...
    }

    /**
     * 列出可选的预置分类模板。
     */
    public function index(): array
    {
        ns()->restrict( [ self::PERMISSION ] );

        return [
            'status' => 'success',
            'data' => $this->templateService->getAllTemplates(),
        ];
    }

    /**
     * 按模板导入分类（按 name + parent_id 幂等去重）。
     */
    public function apply( Request $request ): array
    {
        ns()->restrict( [ self::PERMISSION ] );

        $request->validate( [
            'templateId' => 'required|string|max:80',
        ] );

        $user = $request->user();

        if ( $user === null ) {
            throw ValidationException::withMessages( [
                'user' => [ __( 'Authentication is required.' ) ],
            ] );
        }

        $result = $this->templateService->applyTemplate(
            (string) $request->input( 'templateId' ),
            (int) $user->id
        );

        return [
            'status' => 'success',
            'message' => sprintf(
                __( 'Created %d categories, skipped %d existing ones.' ),
                $result[ 'createdCount' ],
                $result[ 'skippedCount' ]
            ),
            'data' => $result,
        ];
    }
}
