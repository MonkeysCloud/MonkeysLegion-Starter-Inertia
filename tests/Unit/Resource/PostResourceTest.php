<?php

declare(strict_types=1);

namespace Tests\Unit\Resource;

use App\Entity\Post;
use App\Entity\User;
use App\Resource\PostResource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Support\ResponseArray;

#[CoversClass(PostResource::class)]
final class PostResourceTest extends TestCase
{
    private function makePost(): Post
    {
        $author = new User();
        $author->email = 'author@test.com';
        $author->name = 'Author';
        $author->password_hash = 'hash';
        $ref = new \ReflectionProperty($author, 'id');
        $ref->setValue($author, 5);

        $post = new Post();
        $post->title = 'Test Post';
        $post->slug = 'test-post';
        $post->body = 'This is a test body for the post.';
        $post->status = 'draft';
        $post->author = $author;

        $ref = new \ReflectionProperty($post, 'id');
        $ref->setValue($post, 10);
        $ref = new \ReflectionProperty($post, 'created_at');
        $ref->setValue($post, new \DateTimeImmutable('2026-01-01'));
        $ref = new \ReflectionProperty($post, 'updated_at');
        $ref->setValue($post, new \DateTimeImmutable('2026-01-02'));

        return $post;
    }

    #[Test]
    public function toArrayReturnsCorrectStructure(): void
    {
        $post = $this->makePost();
        $data = PostResource::toArray($post);

        $this->assertSame(10, $data['id']);
        $this->assertSame('posts', $data['type']);
        $attributes = ResponseArray::child($data, 'attributes');
        $this->assertSame('Test Post', $attributes['title']);
        $this->assertSame('test-post', $attributes['slug']);
        $this->assertFalse($attributes['is_published']);
        $this->assertArrayHasKey('published_at', $attributes);
        $this->assertNull($attributes['published_at']);
        $this->assertArrayHasKey('excerpt', $attributes);
        $relationships = ResponseArray::child($data, 'relationships');
        $author = ResponseArray::child($relationships, 'author');
        $this->assertSame(5, $author['id']);
        $this->assertSame('users', $author['type']);
    }

    #[Test]
    public function toArrayWithPublishedPost(): void
    {
        $post = $this->makePost();
        $post->publish();
        $data = PostResource::toArray($post);

        $attributes = ResponseArray::child($data, 'attributes');
        $this->assertTrue($attributes['is_published']);
        $this->assertNotNull($attributes['published_at']);
    }

    #[Test]
    public function makeReturnsJsonResponse(): void
    {
        $response = PostResource::make($this->makePost());

        $this->assertSame(200, $response->getStatusCode());
        $body = ResponseArray::decode($response);
        $this->assertArrayHasKey('data', $body);
    }

    #[Test]
    public function collectionReturnsCorrectFormat(): void
    {
        $posts = [$this->makePost(), $this->makePost()];
        $response = PostResource::collection($posts);

        $body = ResponseArray::decode($response);
        $this->assertCount(2, ResponseArray::child($body, 'data'));
        $this->assertSame(2, ResponseArray::child($body, 'meta')['total']);
    }
}
