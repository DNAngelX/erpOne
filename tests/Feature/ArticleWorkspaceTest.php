<?php

use App\Modules\Workspace\Application\ArticleWorkspace;

it('expands article B and retains article A with its branch collapsed', function (): void {
    $workspace = app(ArticleWorkspace::class);
    $workspace->open('article-A');
    expect($workspace->isExpanded('article-A'))->toBeTrue()
        ->and($workspace->openArticleIds())->toBe(['article-A']);

    $workspace->open('article-B');
    expect($workspace->isExpanded('article-B'))->toBeTrue()
        ->and($workspace->isExpanded('article-A'))->toBeFalse()
        ->and($workspace->openArticleIds())->toHaveCount(2)->toContain('article-A', 'article-B');
});
