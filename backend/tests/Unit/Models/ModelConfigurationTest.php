<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Tabla, clave y campos de cada modelo, tal como estaban antes de pasar a atributos. Quitar un
 * `#[Hidden]` enseña datos personales, y un `#[Fillable]` de menos descarta lo que se guarda, sin
 * que falle nada más. Si cambias un modelo a propósito, cambia aquí su fila.
 */
final class ModelConfigurationTest extends TestCase
{
    /** Tabla, clave, tipo de clave, autoincremento, fechas, ocultos, protegidos y rellenables. */
    private const MODELS = [
        'AnchoredComment' => ['anchored_comments', 'id', 'string', false, true, [], ['*'], ['comment_id', 'resource_type', 'resource_id', 'anchor_from', 'anchor_to', 'anchor_text_snapshot', 'anchor_is_valid', 'anchor_last_synced_at']],
        'BlockVersion' => ['block_versions', 'id', 'string', false, false, [], ['*'], ['document_block_id', 'document_id', 'version_number', 'content', 'diff', 'edited_by', 'created_at']],
        'Comment' => ['comments', 'id', 'string', false, true, [], ['*'], ['commentable_type', 'commentable_id', 'commentable_version', 'blockable_type', 'blockable_id', 'parent_id', 'author_id', 'body']],
        'CommentEdit' => ['comment_edits', 'id', 'string', false, false, [], ['*'], ['comment_id', 'previous_body', 'edited_by', 'edited_at']],
        'CommentRead' => ['comment_reads', 'id', 'int', false, false, [], ['*'], ['user_id', 'comment_id', 'read_at']],
        'CourseModule' => ['course_modules', 'id', 'string', false, false, [], ['*'], ['id', 'study_id', 'name']],
        'Document' => ['documents', 'id', 'string', false, true, [], ['*'], ['template_id', 'template_version_id', 'process_id', 'head_entity_version_id']],
        'DocumentBlock' => ['document_blocks', 'id', 'string', false, true, [], ['*'], ['document_id', 'template_block_id', 'content', 'is_filled', 'last_edited_by', 'locked_by', 'locked_at', 'sort_order']],
        'DocumentReview' => ['document_reviews', 'id', 'string', false, true, [], ['*'], ['document_id', 'reviewer_id', 'stage', 'status', 'rejection_reason', 'reviewed_at']],
        'DocumentShare' => ['document_shares', 'id', 'string', false, true, [], ['*'], ['document_id', 'user_id', 'permission', 'granted_by']],
        'DocumentVersion' => ['document_versions', 'id', 'string', false, false, [], ['*'], ['document_id', 'entity_version_id', 'version_number', 'trigger_event', 'triggered_by', 'snapshot_data', 'notes', 'is_immutable', 'created_at']],
        'DocumentVersionBlockLayer' => ['document_version_block_layers', 'id', 'int', false, true, [], [], ['document_version_id', 'document_block_id', 'sort_order', 'inherits_from_previous_publication', 'removed', 'override_payload']],
        'EntityVersion' => ['entity_versions', 'id', 'string', false, true, [], ['*'], ['versionable_type', 'versionable_id', 'version_number', 'base_version_id', 'change_set', 'status', 'created_by', 'published_by', 'published_at', 'changelog', 'snapshot_data', 'is_snapshot_immutable']],
        'NotificationRule' => ['notification_rules', 'id', 'int', true, false, [], [], []],
        'NotificationRuleRun' => ['notification_rule_runs', 'rule_id', 'int', false, false, [], ['*'], ['rule_id', 'last_run_at']],
        'Permission' => ['permissions', 'code', 'string', false, true, [], ['*'], ['code', 'name', 'description']],
        'Process' => ['processes', 'id', 'string', false, true, [], ['*'], ['code', 'name', 'alias', 'icon', 'color', 'description', 'process_parent_id']],
        'Study' => ['studies', 'id', 'string', false, false, [], ['*'], ['id', 'study_type_id', 'name']],
        'StudyType' => ['study_types', 'id', 'string', false, false, [], ['*'], ['id', 'name']],
        'Team' => ['teams', 'id', 'string', false, true, [], ['*'], ['name', 'description', 'owner_id', 'is_department']],
        'TeamMember' => ['team_members', 'id', 'string', false, true, [], ['*'], []],
        'Template' => ['templates', 'id', 'string', false, true, [], ['*'], ['process_id', 'head_entity_version_id', 'theme_id']],
        'TemplateBlock' => ['template_blocks', 'id', 'string', false, true, [], ['*'], ['template_id', 'block_type', 'theme_id', 'apply_theme', 'title', 'default_content', 'description', 'block_state', 'page_break_after', 'sort_order']],
        'TemplateDocumentReviewer' => ['template_document_reviewers', ['template_id', 'user_id'], 'string', false, true, [], ['*'], ['template_id', 'user_id', 'stage']],
        'TemplateReviewer' => ['template_reviewers', 'id', 'string', false, true, [], ['*'], ['template_id', 'user_id', 'stage', 'status']],
        'TemplateVersionBlockLayer' => ['template_version_block_layers', 'id', 'int', false, true, [], [], ['entity_version_id', 'template_block_id', 'sort_order', 'inherits_from_previous_publication', 'removed', 'override_payload']],
        'Theme' => ['themes', 'id', 'string', false, true, [], ['*'], ['name', 'description', 'status', 'is_system', 'created_by', 'team_id', 'palette', 'typography', 'layout', 'accessibility', 'cloned_from_id']],
        'User' => ['users', 'id', 'string', false, false, ['dni', 'employee_id', 'employee_type'], ['*'], ['id', 'email', 'name', 'first_name', 'last_name', 'username', 'employee_id', 'dni', 'employee_type', 'is_active']],
        'UserCourseModule' => ['user_course_modules', 'id', 'string', false, true, [], ['*'], []],
        'UserFavoriteDocument' => ['user_favorite_documents', 'id', 'int', false, true, [], ['*'], ['user_id', 'document_id']],
        'UserFavoriteTemplate' => ['user_favorite_templates', 'id', 'int', false, true, [], ['*'], ['user_id', 'template_version_id']],
        'UserFdw' => ['users', 'id', 'string', false, false, [], ['*'], []],
        'UserStudy' => ['user_studies', 'id', 'string', false, true, [], ['*'], []],
        'UserStudyType' => ['user_study_types', 'id', 'string', false, true, [], ['*'], []],
    ];

    /** @return array<string, array{string}> */
    public static function models(): array
    {
        $names = array_keys(self::MODELS);

        return array_combine($names, array_map(static fn (string $name): array => [$name], $names));
    }

    #[DataProvider('models')]
    public function test_the_configuration_does_not_change(string $name): void
    {
        $model = new ('App\\Models\\'.$name);

        $this->assertSame(self::MODELS[$name], [
            $model->getTable(), $model->getKeyName(), $model->getKeyType(), $model->getIncrementing(), $model->usesTimestamps(),
            $model->getHidden(), $model->getGuarded(), $model->getFillable(),
        ]);
    }

    public function test_every_model_is_listed(): void
    {
        $files = array_map(static fn (string $path): string => basename($path, '.php'), glob(__DIR__.'/../../../app/Models/*.php'));

        $this->assertSame([], array_values(array_diff($files, array_keys(self::MODELS), ['JwtUser'])));
    }
}
