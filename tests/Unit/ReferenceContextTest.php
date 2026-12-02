<?php

namespace Folklore\JsonData\Tests\Unit;

use Folklore\JsonData\Exceptions\ReferenceNotAllowed;
use Folklore\JsonData\JsonReference;
use Folklore\JsonData\ReferenceContext;
use Folklore\JsonData\ReferenceOperation;
use Folklore\JsonData\Tests\Unit\Fixtures\ReferencedMedia;
use Folklore\JsonData\Tests\Unit\Fixtures\ReferencedPrize;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('core')]
class ReferenceContextTest extends TestCase
{
    public function test_a_context_tells_the_operation()
    {
        $owner = new ReferencedPrize(['id' => 3]);
        $context = new ReferenceContext(
            operation: ReferenceOperation::Write,
            key: 'media',
            target: JsonReference::to(ReferencedMedia::class)->by('uid'),
            ownerClass: ReferencedPrize::class,
            owner: $owner,
            attribute: 'data',
            path: 'image.fr',
            relation: 'medias',
        );

        $this->assertTrue($context->isWrite());
        $this->assertFalse($context->isRead());
        $this->assertSame($owner, $context->owner);
        $this->assertSame('uid', $context->target->column());
    }

    public function test_a_batch_has_no_owner_and_no_path()
    {
        $context = new ReferenceContext(
            operation: ReferenceOperation::Read,
            key: 'media',
            target: JsonReference::to(ReferencedMedia::class)->by('uid'),
            ownerClass: ReferencedPrize::class,
            owner: null,
            attribute: 'data',
        );

        $this->assertTrue($context->isRead());
        $this->assertNull($context->path);
        $this->assertNull($context->relation);
    }

    public function test_a_context_at_another_path_keeps_the_rest()
    {
        $owner = new ReferencedPrize(['id' => 3]);
        $context = new ReferenceContext(
            operation: ReferenceOperation::Write,
            key: 'media',
            target: JsonReference::to(ReferencedMedia::class)->by('uid'),
            ownerClass: ReferencedPrize::class,
            owner: $owner,
            attribute: 'data',
            relation: 'medias',
        );

        $atPath = $context->withPath('gallery.2');

        $this->assertNull($context->path);
        $this->assertSame('gallery.2', $atPath->path);
        $this->assertEquals($context, $atPath->withPath(null));
        $this->assertSame($owner, $atPath->owner);
        $this->assertSame('medias', $atPath->relation);
    }

    public function test_a_refusal_names_the_owner_the_model_and_the_path()
    {
        $context = new ReferenceContext(
            operation: ReferenceOperation::Write,
            key: 'medias',
            target: JsonReference::to(ReferencedMedia::class),
            ownerClass: ReferencedPrize::class,
            owner: null,
            attribute: 'images',
            path: 'logo',
        );

        $exception = ReferenceNotAllowed::for(new ReferencedMedia(['id' => 12]), $context);

        $this->assertSame(
            'A ['.ReferencedPrize::class.'] may not refer to ['.ReferencedMedia::class.'] 12 at [images.logo].',
            $exception->getMessage(),
        );
    }
}
