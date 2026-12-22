<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleWriteMapCache;

/**
 * Keep property reads dynamic in this mapping. Only the write map describes postId.
 *
 * @property int $id
 * @property int $postId
 * @property string $body
 */
final class Comment extends \stdClass {}
