<?php

use App\Modules\Workspace\Application\ArticleWorkspace;
use App\Modules\Workspace\Application\OrderFilterPanel;

it('keeps order filter visibility local to its workspace', function (): void {
    $panel = new OrderFilterPanel;
    $otherPanel = new OrderFilterPanel;
    $panel->open();

    expect($otherPanel->isVisible())->toBeFalse()
        ->and($otherPanel->visibleControls())->toBe([]);
});

it('reselects a retained article only in the workspace that opened it', function (): void {
    $workspace = new ArticleWorkspace;
    $otherWorkspace = new ArticleWorkspace;
    $workspace->open('article-A');
    $workspace->open('article-B');
    $workspace->open('article-A');

    expect($workspace->openArticleIds())->toHaveCount(2)->toContain('article-A', 'article-B')
        ->and($workspace->isExpanded('article-A'))->toBeTrue()
        ->and($workspace->isExpanded('article-B'))->toBeFalse()
        ->and($otherWorkspace->isExpanded('article-A'))->toBeFalse()
        ->and($otherWorkspace->openArticleIds())->toBe([]);
});
