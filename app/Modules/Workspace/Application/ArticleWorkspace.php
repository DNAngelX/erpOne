<?php

namespace App\Modules\Workspace\Application;

final class ArticleWorkspace
{
    /** @var list<string> */
    private array $openArticleIds = [];

    private ?string $expandedArticleId = null;

    public function open(string $articleId): void
    {
        if (! in_array($articleId, $this->openArticleIds, true)) {
            $this->openArticleIds[] = $articleId;
        }

        $this->expandedArticleId = $articleId;
    }

    /** @return list<string> */
    public function openArticleIds(): array
    {
        return $this->openArticleIds;
    }

    public function isExpanded(string $articleId): bool
    {
        return $this->expandedArticleId === $articleId;
    }
}
