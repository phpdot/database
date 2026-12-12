<?php

declare(strict_types=1);

/**
 * Defines an index on a schema blueprint.
 *
 * Supports primary, unique, index, fulltext, and spatial index types.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Schema;

use PHPdot\Database\Query\Expression;

final class IndexDefinition
{
    private string $algorithm = '';

    private string $language = '';

    private string $predicate = '';

    private string $comment = '';

    /**
     * Define an index of the given type over one or more columns.
     *
     * @param string $type The index type (primary, unique, index, fulltext, spatial)
     * @param string|Expression|list<string|Expression> $columns The column(s) in the index
     * @param string|null $name Optional index name
     */
    public function __construct(
        private readonly string $type,
        private readonly string|Expression|array $columns,
        private readonly null|string $name = null,
    ) {}

    /**
     * Set the index algorithm (BTREE, HASH, etc.).
     *
     * @param string $algorithm The index algorithm
     *
     * @return self
     */
    public function algorithm(string $algorithm): self
    {
        $this->algorithm = $algorithm;

        return $this;
    }

    /**
     * Set the fulltext search language.
     *
     * @param string $language The language for fulltext indexing
     *
     * @return IndexDefinition
     */
    public function language(string $language): self
    {
        $this->language = $language;

        return $this;
    }

    /**
     * Index only the rows the predicate holds for (a partial index): a unique index on live
     * rows is `->where('deleted_at IS NULL')`. The predicate is SQL, written as it is.
     *
     * @param string $predicate The SQL condition, without WHERE
     *
     * @return $this
     */
    public function where(string $predicate): self
    {
        $this->predicate = $predicate;

        return $this;
    }

    /**
     * Say which read the index serves; kept in the database beside the index.
     *
     * @param string $comment The comment
     *
     * @return $this
     */
    public function comment(string $comment): self
    {
        $this->comment = $comment;

        return $this;
    }

    /**
     * The partial-index predicate, or an empty string.
     */
    public function getPredicate(): string
    {
        return $this->predicate;
    }

    /**
     * The index comment, or an empty string.
     */
    public function getComment(): string
    {
        return $this->comment;
    }

    /**
     * Get the index type.
     *
     * @return string
     */
    public function getType(): string
    {
        return $this->type;
    }

    /**
     * Get the indexed column(s).
     *
     * @return string|Expression|list<string|Expression>
     */
    public function getColumns(): string|Expression|array
    {
        return $this->columns;
    }

    /**
     * Get the optional index name.
     *
     * @return ?string
     */
    public function getName(): null|string
    {
        return $this->name;
    }

    /**
     * Get the index algorithm.
     *
     * @return string
     */
    public function getAlgorithm(): string
    {
        return $this->algorithm;
    }

    /**
     * Get the fulltext search language.
     *
     * @return string
     */
    public function getLanguage(): string
    {
        return $this->language;
    }
}
