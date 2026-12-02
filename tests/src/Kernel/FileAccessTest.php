<?php

namespace Drupal\Tests\private_files_adapter\Kernel;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\Tests\group\Traits\GroupTestTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\group\PermissionScopeInterface;
use Drupal\jwt\JsonWebToken\JsonWebToken;
use Drupal\media\Entity\Media;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Tests the file access that private_files_adapter grants to Cantaloupe.
 *
 * Cantaloupe fetches a private source image with the viewer's JWT in the
 * Authorization header. The module allows the file when the JWT's user may
 * view the group media item that uses it.
 *
 * @group private_files_adapter
 */
#[RunTestsInSeparateProcesses]
class FileAccessTest extends EntityKernelTestBase {

  use GroupTestTrait;
  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity',
    'flexible_permissions',
    'options',
    'group',
    'groupmedia',
    'file',
    'image',
    'media',
    'key',
    'jwt',
    'jwt_auth_issuer',
    'jwt_auth_consumer',
    'jwt_test',
    'private_files_adapter',
  ];

  /**
   * A member of group A.
   *
   * @var \Drupal\user\UserInterface
   */
  protected $member;

  /**
   * A member of group B only.
   *
   * @var \Drupal\user\UserInterface
   */
  protected $otherMember;

  /**
   * A user in no group.
   *
   * @var \Drupal\user\UserInterface
   */
  protected $outsider;

  /**
   * Group A.
   *
   * @var \Drupal\group\Entity\GroupInterface
   */
  protected $groupA;

  /**
   * Group B.
   *
   * @var \Drupal\group\Entity\GroupInterface
   */
  protected $groupB;

  /**
   * The private file of a media item in group A.
   *
   * @var \Drupal\file\FileInterface
   */
  protected $fileA;

  /**
   * The private file of a media item in group B.
   *
   * @var \Drupal\file\FileInterface
   */
  protected $fileB;

  /**
   * The private file of a media item in no group.
   *
   * @var \Drupal\file\FileInterface
   */
  protected $fileUngrouped;

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem() {
    parent::setUpFilesystem();
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('group');
    $this->installEntitySchema('group_relationship');
    $this->installEntitySchema('group_config_wrapper');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig([
      'system',
      'field',
      'file',
      'image',
      'media',
      'group',
      'key',
      'jwt',
      'jwt_test',
    ]);
    mkdir($this->siteDirectory . '/private', 0777, TRUE);

    // A file media type that stores its files in private://, as on the
    // sites.
    $media_type = $this->createMediaType('file', ['id' => 'document']);
    $storage = $media_type->getSource()
      ->getSourceFieldDefinition($media_type)
      ->getFieldStorageDefinition();
    $storage->setSetting('uri_scheme', 'private')->save();

    $group_type = $this->createGroupType([
      'id' => 'access',
      'creator_membership' => FALSE,
    ]);
    $this->entityTypeManager->getStorage('group_relationship_type')
      ->createFromPlugin($group_type, 'group_media:document')
      ->save();
    $this->createGroupRole([
      'group_type' => 'access',
      'scope' => PermissionScopeInterface::INSIDER_ID,
      'global_role' => RoleInterface::AUTHENTICATED_ID,
      'permissions' => ['view group_media:document entity'],
    ]);

    $this->groupA = $this->createGroup(['type' => 'access', 'label' => 'A']);
    $this->groupB = $this->createGroup(['type' => 'access', 'label' => 'B']);

    // Make sure no test user is user 1.
    $this->createUser();
    $this->member = $this->createUser();
    $this->groupA->addMember($this->member);
    $this->otherMember = $this->createUser();
    $this->groupB->addMember($this->otherMember);
    $this->outsider = $this->createUser();

    $this->fileA = $this->createMediaFile('private://a.jpg', $this->groupA);
    $this->fileB = $this->createMediaFile('private://b.jpg', $this->groupB);
    $this->fileUngrouped = $this->createMediaFile('private://free.jpg');
  }

  /**
   * Creates a file and a document media item using it.
   *
   * @param string $uri
   *   The file URI.
   * @param \Drupal\group\Entity\GroupInterface|null $group
   *   (optional) The group to add the media item to.
   *
   * @return \Drupal\file\FileInterface
   *   The file.
   */
  protected function createMediaFile(string $uri, ?GroupInterface $group = NULL): FileInterface {
    $file = $this->createFile($uri);
    $media = Media::create([
      'bundle' => 'document',
      'name' => basename($uri),
      'field_media_file' => $file->id(),
      'uid' => 1,
    ]);
    $media->save();
    if ($group) {
      $group->addRelationship($media, 'group_media:document');
    }
    return $file;
  }

  /**
   * Creates a permanent file owned by user 1.
   *
   * @param string $uri
   *   The file URI.
   *
   * @return \Drupal\file\FileInterface
   *   The file.
   */
  protected function createFile(string $uri): FileInterface {
    file_put_contents($uri, 'image data');
    $file = File::create(['uri' => $uri, 'uid' => 1]);
    $file->setPermanent();
    $file->save();
    return $file;
  }

  /**
   * Returns a signed JWT like the one jwt_auth_issuer gives a user.
   *
   * @param \Drupal\Core\Session\AccountInterface|int $account
   *   The account, or a user ID.
   * @param int $expires
   *   Seconds until the token expires (negative: expired).
   *
   * @return string
   *   The encoded token.
   */
  protected function jwt($account, int $expires = 3600): string {
    $jwt = new JsonWebToken();
    $jwt->setClaim('iat', time());
    $jwt->setClaim('exp', time() + $expires);
    $jwt->setClaim(['drupal', 'uid'], is_int($account) ? $account : (int) $account->id());
    return $this->container->get('jwt.transcoder')->encode($jwt);
  }

  /**
   * Makes the current request a Cantaloupe source request.
   *
   * @param string|null $authorization
   *   The Authorization header, or NULL for none.
   * @param string|null $user_agent
   *   The User-Agent header, or NULL for none.
   */
  protected function setRequest(?string $authorization, ?string $user_agent = 'Cantaloupe/5.0.6'): void {
    $server = [];
    if ($user_agent !== NULL) {
      $server['HTTP_USER_AGENT'] = $user_agent;
    }
    if ($authorization !== NULL) {
      $server['HTTP_AUTHORIZATION'] = $authorization;
    }
    $request = Request::create('/system/files/a.jpg', 'GET', [], [], [], $server);
    if ($user_agent === NULL) {
      // Request::create() sets "Symfony".
      $request->server->remove('HTTP_USER_AGENT');
      $request->headers->remove('User-Agent');
    }
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $this->container->get('entity_type.manager')
      ->getAccessControlHandler('file')
      ->resetCache();
  }

  /**
   * Calls the module's hook_file_access() implementation.
   *
   * @param \Drupal\file\FileInterface $file
   *   The file.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   (optional) The account; anonymous by default.
   * @param string $operation
   *   (optional) The operation.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The hook's result.
   */
  protected function hookResult(FileInterface $file, ?AccountInterface $account = NULL, string $operation = 'download'): AccessResultInterface {
    return private_files_adapter_file_access($file, $operation, $account ?? new AnonymousUserSession());
  }

  /**
   * A group member's JWT opens the files of the group's media.
   */
  public function testGroupMemberAllowed(): void {
    $this->setRequest('Bearer ' . $this->jwt($this->member));
    $this->assertTrue($this->hookResult($this->fileA)->isAllowed());
    $this->assertTrue($this->hookResult($this->fileA, $this->member)->isAllowed());
    $this->assertTrue($this->fileA->access('download', $this->member));
    $this->assertTrue($this->fileA->access('download', new AnonymousUserSession()));

    $this->setRequest('Bearer ' . $this->jwt($this->otherMember));
    $this->assertTrue($this->hookResult($this->fileB)->isAllowed());
    $this->assertTrue($this->fileB->access('download', $this->otherMember));
  }

  /**
   * A JWT does not open the files of groups its user is not in.
   */
  public function testNonMemberRefused(): void {
    foreach ([$this->outsider, $this->otherMember] as $account) {
      $this->setRequest('Bearer ' . $this->jwt($account));
      $this->assertFalse($this->hookResult($this->fileA)->isAllowed(), $account->getAccountName());
      $this->assertFalse($this->hookResult($this->fileA, $account)->isAllowed(), $account->getAccountName());
      $this->assertFalse($this->fileA->access('download', $account), $account->getAccountName());
      $this->assertFalse($this->fileA->access('download', new AnonymousUserSession()));
    }
  }

  /**
   * Invalid, expired or missing tokens open nothing and don't fail.
   */
  public function testInvalidTokensRefused(): void {
    $valid = $this->jwt($this->member);
    $parts = explode('.', $valid);
    $tampered_payload = rtrim(strtr(base64_encode(json_encode([
      'iat' => time(),
      'exp' => time() + 3600,
      'drupal' => ['uid' => (int) $this->member->id()],
      'extra' => 'x',
    ])), '+/', '-_'), '=');
    $no_uid = new JsonWebToken();
    $no_uid->setClaim('exp', time() + 3600);
    $no_uid = $this->container->get('jwt.transcoder')->encode($no_uid);

    $authorizations = [
      'expired' => 'Bearer ' . $this->jwt($this->member, -86400),
      'bad signature' => 'Bearer ' . $parts[0] . '.' . $parts[1] . '.' . strrev($parts[2]),
      'changed payload' => 'Bearer ' . $parts[0] . '.' . $tampered_payload . '.' . $parts[2],
      'unsigned' => 'Bearer ' . rtrim(strtr(base64_encode('{"alg":"none","typ":"JWT"}'), '+/', '-_'), '=') . '.' . $parts[1] . '.',
      'garbage' => 'Bearer not-a-token',
      'no uid claim' => 'Bearer ' . $no_uid,
      'unknown user' => 'Bearer ' . $this->jwt(9999),
      'basic auth' => 'Basic ' . base64_encode('admin:admin'),
      'empty' => '',
      'missing' => NULL,
    ];
    foreach ($authorizations as $case => $authorization) {
      $this->setRequest($authorization);
      $result = $this->hookResult($this->fileA);
      $this->assertTrue($result->isNeutral(), $case);
      $this->assertFalse($this->fileA->access('download', new AnonymousUserSession()), $case);
      $this->assertFalse($this->fileA->access('download', $this->outsider), $case);
    }
  }

  /**
   * A blocked user's token no longer opens files.
   */
  public function testBlockedUserRefused(): void {
    $token = $this->jwt($this->member);
    $this->member->block()->save();
    $this->setRequest('Bearer ' . $token);
    $this->assertFalse($this->fileA->access('download', new AnonymousUserSession()));
    $this->assertFalse($this->hookResult($this->fileA)->isAllowed());
  }

  /**
   * Only requests from Cantaloupe are considered.
   */
  public function testOnlyCantaloupe(): void {
    $token = 'Bearer ' . $this->jwt($this->member);
    foreach (['Mozilla/5.0', '', NULL] as $user_agent) {
      $this->setRequest($token, $user_agent);
      $errors = [];
      set_error_handler(function (int $level, string $message) use (&$errors) {
        $errors[] = $message;
        return TRUE;
      });
      try {
        $result = $this->hookResult($this->fileA);
      }
      finally {
        restore_error_handler();
      }
      $this->assertSame([], $errors, var_export($user_agent, TRUE) . ': ' . implode('; ', $errors));
      $this->assertTrue($result->isNeutral(), var_export($user_agent, TRUE));
      $this->assertFalse($this->fileA->access('download', new AnonymousUserSession()));
    }
  }

  /**
   * Files that are not used by a group media item are left to core.
   */
  public function testFilesOutsideGroups(): void {
    $this->setRequest('Bearer ' . $this->jwt($this->member));

    // A media item in no group.
    $this->assertTrue($this->hookResult($this->fileUngrouped)->isNeutral());
    $this->assertFalse($this->fileUngrouped->access('download', new AnonymousUserSession()));

    // A file nothing uses.
    $unused = $this->createFile('private://unused.jpg');
    $this->assertTrue($this->hookResult($unused)->isNeutral());
    $this->assertFalse($unused->access('download', new AnonymousUserSession()));

    // A file used by another entity type only.
    $other = $this->createFile('private://avatar.jpg');
    $this->container->get('file.usage')->add($other, 'file', 'user', $this->outsider->id());
    $this->assertTrue($this->hookResult($other)->isNeutral());
    $this->assertFalse($other->access('download', $this->member));
  }

  /**
   * The token only grants reading the file, not changing or deleting it.
   */
  public function testOnlyReadOperations(): void {
    $this->setRequest('Bearer ' . $this->jwt($this->member));
    $this->assertTrue($this->hookResult($this->fileA, $this->member, 'view')->isAllowed());
    foreach (['delete', 'update'] as $operation) {
      $this->assertFalse($this->fileA->access($operation, $this->member), "$operation access");
      $this->assertFalse($this->hookResult($this->fileA, $this->member, $operation)->isAllowed(), "$operation hook result");
    }
  }

  /**
   * Public files stay downloadable by everyone.
   */
  public function testPublicFiles(): void {
    $public = $this->createMediaFile('public://public.jpg', $this->groupA);
    $this->setRequest(NULL, NULL);
    $this->assertTrue($public->access('download', new AnonymousUserSession()));
    $this->setRequest('Bearer ' . $this->jwt($this->outsider));
    $this->assertTrue($public->access('download', new AnonymousUserSession()));
    $this->assertTrue($public->access('download', $this->outsider));
  }

  /**
   * Cantaloupe's request for a private file through the download route.
   */
  public function testDownloadRoute(): void {
    $this->container->get('router.builder')->rebuild();
    $blocked = $this->createUser();
    $this->groupA->addMember($blocked);
    $blocked_token = $this->jwt($blocked);
    $blocked->block()->save();
    $responses = [];
    $cases = [
      'member' => 'Bearer ' . $this->jwt($this->member),
      'blocked member' => 'Bearer ' . $blocked_token,
      'other member' => 'Bearer ' . $this->jwt($this->otherMember),
      'outsider' => 'Bearer ' . $this->jwt($this->outsider),
      'expired' => 'Bearer ' . $this->jwt($this->member, -86400),
      'garbage' => 'Bearer not-a-token',
      'missing' => NULL,
    ];
    foreach ($cases as $case => $authorization) {
      $server = ['HTTP_USER_AGENT' => 'Cantaloupe/5.0.6'];
      if ($authorization !== NULL) {
        $server['HTTP_AUTHORIZATION'] = $authorization;
      }
      $request = Request::create('/system/files/a.jpg', 'GET', [], [], [], $server);
      $request->setSession(new Session(new MockArraySessionStorage()));
      $response = $this->container->get('http_kernel')->handle($request);
      $responses[$case] = $response->getStatusCode();
      // Start the next request as anonymous.
      $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    }
    $this->assertSame([
      'member' => 200,
      'blocked member' => 403,
      'other member' => 403,
      'outsider' => 403,
      'expired' => 403,
      'garbage' => 403,
      'missing' => 403,
    ], $responses);
  }

}
