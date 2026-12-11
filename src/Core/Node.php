<?php

declare(strict_types=1);

namespace Rupirate\Negotiate\Core;

use ArrayAccess;
use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * One NYML node. A leaf (text value) has $value set and no children; a
 * block has $value === null and an ordered map of child nodes.
 * $line is the 1-based source line of the key (null for the root).
 *
 * This unifies the reference implementation's (value, line) tuples and
 * dict blocks into a single node type. Children preserve file order,
 * which is render order.
 *
 * @implements ArrayAccess<string, Node>
 * @implements IteratorAggregate<string, Node>
 */
class Node implements ArrayAccess, Countable, IteratorAggregate
{
    /** @var array<string, Node> ordered children, keyed by NYML key */
    public array $children = [];

    public function __construct(
        public ?string $value = null,
        public ?int $line = null,
    ) {
    }

    public static function leaf(string $value, ?int $line = null): self
    {
        return new self($value, $line);
    }

    public static function block(?int $line = null): self
    {
        return new self(null, $line);
    }

    public function isLeaf(): bool
    {
        return $this->value !== null;
    }

    public function isBlock(): bool
    {
        return $this->value === null;
    }

    public function has(string $key): bool
    {
        return isset($this->children[$key]);
    }

    public function get(string $key): ?Node
    {
        return $this->children[$key] ?? null;
    }

    /** Leaf value of a child, or $default when absent / not a leaf. */
    public function childValue(string $key, ?string $default = null): ?string
    {
        $child = $this->children[$key] ?? null;

        return $child?->value ?? $default;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->children);
    }

    /**
     * Plain nested representation, mirroring the reference _plain():
     * a leaf becomes its string value, a block an ordered assoc array.
     *
     * @return string|array<string, mixed>
     */
    public function toPlain(): string|array
    {
        if ($this->value !== null) {
            return $this->value;
        }
        $out = [];
        foreach ($this->children as $key => $child) {
            $out[$key] = $child->toPlain();
        }

        return $out;
    }

    public function count(): int
    {
        return count($this->children);
    }

    /** @return Traversable<string, Node> */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->children);
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->children[$offset]);
    }

    public function offsetGet(mixed $offset): ?Node
    {
        return $this->children[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            throw new NymlError('NYML node children must be keyed by name');
        }
        $this->children[(string) $offset] = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->children[$offset]);
    }
}
