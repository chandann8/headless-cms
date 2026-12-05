<?php

declare(strict_types=1);

namespace Drupal\news_api\Controller;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Custom API controller for headless NewsApp articles.
 */
final class NewsApiController extends ControllerBase {

  /**
   * The file URL generator service.
   */
  protected FileUrlGeneratorInterface $fileUrlGenerator;

  /**
   * Constructs a NewsApiController object.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    FileUrlGeneratorInterface $file_url_generator,
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->fileUrlGenerator = $file_url_generator;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('file_url_generator'),
    );
  }

  /**
   * Returns paginated news articles filtered by category and optional search query.
   *
   * Example: GET /api/v1/news?category=technology&q=ai&page=1&limit=6
   */
  public function getNews(Request $request): CacheableJsonResponse {
    $category = strtolower(trim((string) $request->query->get('category', 'general')));
    $search = trim((string) $request->query->get('q', ''));
    $page = max(1, (int) $request->query->get('page', 1));
    $limit = min(50, max(1, (int) $request->query->get('limit', 6)));
    $offset = ($page - 1) * $limit;

    $storage = $this->entityTypeManager->getStorage('node');

    $query = $storage->getQuery()
      ->condition('type', 'news_article')
      ->condition('status', 1)
      ->accessCheck(TRUE);

    if ($category !== '' && $category !== 'general') {
      $query->condition('field_category.entity:taxonomy_term.name', $category, 'LIKE');
    }

    if ($search !== '') {
      $orGroup = $query->orConditionGroup()
        ->condition('title', $search, 'CONTAINS')
        ->condition('field_description', $search, 'CONTAINS');
      $query->condition($orGroup);
    }

    // Count total matching articles for pagination.
    $countQuery = clone $query;
    $total = (int) $countQuery->count()->execute();

    // Fetch current page slice.
    $nids = $query
      ->sort('created', 'DESC')
      ->range($offset, $limit)
      ->execute();

    $nodes = $storage->loadMultiple($nids);
    $articles = [];
    $cacheTags = ['node_list:news_article'];

    foreach ($nodes as $node) {
      $imageUrl = '';
      if ($node->hasField('field_image') && !$node->get('field_image')->isEmpty()) {
        $file = $node->get('field_image')->entity;
        if ($file) {
          $imageUrl = $this->fileUrlGenerator->generateAbsoluteString($file->getFileUri());
        }
      }

      $categoryName = 'General';
      if ($node->hasField('field_category') && !$node->get('field_category')->isEmpty()) {
        $term = $node->get('field_category')->entity;
        if ($term) {
          $categoryName = $term->label();
          $cacheTags[] = 'taxonomy_term:' . $term->id();
        }
      }

      $newsUrl = '#';
      if ($node->hasField('field_external_url') && !$node->get('field_external_url')->isEmpty()) {
        $newsUrl = (string) $node->get('field_external_url')->uri;
      }

      $description = '';
      if ($node->hasField('field_description') && !$node->get('field_description')->isEmpty()) {
        $description = (string) $node->get('field_description')->value;
      }

      $articles[] = [
        'id' => (int) $node->id(),
        'title' => $node->getTitle(),
        'description' => $description,
        'imageUrl' => $imageUrl,
        'newsUrl' => $newsUrl,
        'category' => $categoryName,
        'author' => $node->getOwner()?->getDisplayName() ?? 'Editorial',
        'publishedAt' => date('c', (int) $node->getCreatedTime()),
      ];
    }

    $response = new CacheableJsonResponse([
      'status' => 'ok',
      'totalResults' => $total,
      'page' => $page,
      'limit' => $limit,
      'totalPages' => max(1, (int) ceil($total / $limit)),
      'articles' => $articles,
    ]);

    $cacheMetadata = (new CacheableMetadata())
      ->setCacheTags(array_unique($cacheTags))
      ->setCacheContexts([
        'url.query_args:category',
        'url.query_args:q',
        'url.query_args:page',
        'url.query_args:limit',
      ]);

    $response->addCacheableDependency($cacheMetadata);
    $this->addCorsHeaders($response);

    return $response;
  }

  /**
   * Returns full details for a single news article by Node ID.
   *
   * Example: GET /api/v1/news/5
   */
  public function getArticle(int $id): CacheableJsonResponse {
    $node = $this->entityTypeManager->getStorage('node')->load($id);

    if (!$node || $node->bundle() !== 'news_article' || !$node->isPublished()) {
      $notFound = new CacheableJsonResponse([
        'status' => 'error',
        'message' => 'Article not found.',
      ], 404);
      $this->addCorsHeaders($notFound);
      return $notFound;
    }

    $imageUrl = '';
    if ($node->hasField('field_image') && !$node->get('field_image')->isEmpty()) {
      $file = $node->get('field_image')->entity;
      if ($file) {
        $imageUrl = $this->fileUrlGenerator->generateAbsoluteString($file->getFileUri());
      }
    }

    $categoryName = 'General';
    if ($node->hasField('field_category') && !$node->get('field_category')->isEmpty()) {
      $term = $node->get('field_category')->entity;
      if ($term) {
        $categoryName = $term->label();
      }
    }

    $description = '';
    if ($node->hasField('field_description') && !$node->get('field_description')->isEmpty()) {
      $description = (string) $node->get('field_description')->value;
    }

    // Use the standard body field if it exists, otherwise fall back to description.
    $body = $description;
    if ($node->hasField('body') && !$node->get('body')->isEmpty()) {
      $body = (string) $node->get('body')->value;
    }

    $newsUrl = '';
    if ($node->hasField('field_external_url') && !$node->get('field_external_url')->isEmpty()) {
      $newsUrl = (string) $node->get('field_external_url')->uri;
    }

    $response = new CacheableJsonResponse([
      'status' => 'ok',
      'article' => [
        'id' => (int) $node->id(),
        'title' => $node->getTitle(),
        'description' => $description,
        'body' => $body,
        'imageUrl' => $imageUrl,
        'category' => $categoryName,
        'author' => $node->getOwner()?->getDisplayName() ?? 'Editorial',
        'newsUrl' => $newsUrl,
        'publishedAt' => date('c', (int) $node->getCreatedTime()),
      ],
    ]);

    $response->addCacheableDependency($node);
    $this->addCorsHeaders($response);

    return $response;
  }

  /**
   * Attaches CORS headers to the API response.
   */
  private function addCorsHeaders(CacheableJsonResponse $response): void {
    $response->headers->set('Access-Control-Allow-Origin', '*');
    $response->headers->set('Access-Control-Allow-Methods', 'GET, OPTIONS');
  }

}