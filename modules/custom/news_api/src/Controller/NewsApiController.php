<?php

declare(strict_types=1);

namespace Drupal\news_api\Controller;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Site\Settings;
use Drupal\user\UserAuthInterface;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Custom API controller for headless NewsApp articles with JWT auth and rate limiting.
 */
final class NewsApiController extends ControllerBase {

  /**
   * Max allowed API requests per time window per user.
   */
  private const RATE_LIMIT_THRESHOLD = 60;

  /**
   * Rate limit window in seconds.
   */
  private const RATE_LIMIT_WINDOW = 60;

  /**
   * JWT time-to-live in seconds (1 hour).
   */
  private const JWT_TTL = 3600;

  /**
   * Constructs a NewsApiController object.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
    protected UserAuthInterface $userAuth,
    protected FloodInterface $flood,
  ) {
    $this->entityTypeManager = $entity_type_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('file_url_generator'),
      $container->get('user.auth'),
      $container->get('flood'),
    );
  }

  /**
   * Authenticates a Drupal user once and returns a signed JWT.
   *
   * Example: POST /api/v1/login  Body: { "username": "...", "password": "..." }
   */
  public function login(Request $request): JsonResponse {
    if ($request->getMethod() === 'OPTIONS') {
      return new JsonResponse(null, 204);
    }

    $clientIp = $request->getClientIp() ?? 'unknown';

    // Rate limit failed login attempts by IP (max 10 per 5 minutes).
    if (!$this->flood->isAllowed('news_api.failed_auth', 10, 300, $clientIp)) {
      return $this->errorResponse('Too many login attempts. Try again later.', 429, [
        'Retry-After' => '300',
      ]);
    }

    $data = json_decode($request->getContent(), TRUE);
    $username = trim((string) ($data['username'] ?? ''));
    $password = (string) ($data['password'] ?? '');

    if ($username === '' || $password === '') {
      return $this->errorResponse('Username and password are required.', 400);
    }

    $uid = $this->userAuth->authenticate($username, $password);
    if (!$uid) {
      $this->flood->register('news_api.failed_auth', 300, $clientIp);
      return $this->errorResponse('Invalid username or password.', 401);
    }

    $account = $this->entityTypeManager->getStorage('user')->load($uid);
    if (!$account || !$account->isActive()) {
      return $this->errorResponse('User account is blocked or inactive.', 403);
    }

    $secret = (string) Settings::get('news_api_jwt_secret', '');
    if ($secret === '') {
      return $this->errorResponse('JWT secret is not configured on the server.', 500);
    }

    $now = time();
    $payload = [
      'iss' => $request->getSchemeAndHttpHost(),
      'iat' => $now,
      'exp' => $now + self::JWT_TTL,
      'sub' => (int) $uid,
      'username' => $account->getAccountName(),
    ];

    $token = JWT::encode($payload, $secret, 'HS256');

    return new JsonResponse([
      'status' => 'ok',
      'token' => $token,
      'expiresIn' => self::JWT_TTL,
      'user' => [
        'uid' => (int) $uid,
        'name' => $account->getDisplayName(),
      ],
    ]);
  }

  /**
   * Returns paginated news articles filtered by category and optional search query.
   *
   * Example: GET /api/v1/news?category=technology&q=ai&page=1&limit=6
   */
  public function getNews(Request $request): JsonResponse {
    if ($errorResponse = $this->authenticateAndRateLimit($request)) {
      return $errorResponse;
    }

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

    $countQuery = clone $query;
    $total = (int) $countQuery->count()->execute();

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
        'headers:Authorization',
        'url.query_args:category',
        'url.query_args:q',
        'url.query_args:page',
        'url.query_args:limit',
      ]);

    $response->addCacheableDependency($cacheMetadata);

    return $response;
  }

  /**
   * Returns full details for a single news article by Node ID.
   *
   * Example: GET /api/v1/news/5
   */
  public function getArticle(int $id, Request $request): JsonResponse {
    if ($errorResponse = $this->authenticateAndRateLimit($request)) {
      return $errorResponse;
    }

    $node = $this->entityTypeManager->getStorage('node')->load($id);

    if (!$node || $node->bundle() !== 'news_article' || !$node->isPublished()) {
      return new JsonResponse([
        'status' => 'error',
        'message' => 'Article not found.',
      ], 404);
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

    return $response;
  }

  /**
   * Validates the Bearer JWT and enforces per-user rate limits.
   *
   * Returns a JsonResponse on failure, or NULL if the request is allowed.
   */
  private function authenticateAndRateLimit(Request $request): ?JsonResponse {
    if ($request->getMethod() === 'OPTIONS') {
      return new JsonResponse(null, 204);
    }

    $authHeader = (string) $request->headers->get('Authorization', '');
    if (!preg_match('/^Bearer\s+(\S+)$/i', $authHeader, $matches)) {
      return $this->errorResponse('Missing or malformed Bearer token.', 401);
    }

    $secret = (string) Settings::get('news_api_jwt_secret', '');
    if ($secret === '') {
      return $this->errorResponse('JWT secret is not configured on the server.', 500);
    }

    try {
      $decoded = JWT::decode($matches[1], new Key($secret, 'HS256'));
    }
    catch (ExpiredException) {
      return $this->errorResponse('Token has expired. Please log in again.', 401);
    }
    catch (\Throwable) {
      return $this->errorResponse('Invalid authentication token.', 401);
    }

    $uid = (int) ($decoded->sub ?? 0);
    if ($uid <= 0) {
      return $this->errorResponse('Invalid token subject.', 401);
    }

    // Enforce API rate limit per authenticated user.
    $rateLimitId = 'user:' . $uid;
    if (!$this->flood->isAllowed('news_api.request', self::RATE_LIMIT_THRESHOLD, self::RATE_LIMIT_WINDOW, $rateLimitId)) {
      return $this->errorResponse('Rate limit exceeded. Please slow down.', 429, [
        'Retry-After' => (string) self::RATE_LIMIT_WINDOW,
      ]);
    }

    $this->flood->register('news_api.request', self::RATE_LIMIT_WINDOW, $rateLimitId);

    return NULL;
  }

  /**
   * Builds a standardized JSON error response.
   */
  private function errorResponse(string $message, int $status, array $extraHeaders = []): JsonResponse {
    $response = new JsonResponse([
      'status' => 'error',
      'message' => $message,
    ], $status);

    foreach ($extraHeaders as $key => $value) {
      $response->headers->set($key, $value);
    }

    return $response;
  }

}