<?php

/**
 * `phlab_clone_uris`, against real storage, with repositories served over SSH
 * only, as in production.
 */
final class PhlabCloneURIsTestCase extends PhabricatorTestCase {

  const SSH = 'ssh://diffusion@phabricator.example.com';

  protected function getPhabricatorTestCaseConfiguration(): array {
    return [
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    ];
  }

  public function testShortNameComesBeforeCallsignAndID(): void {
    $env = $this->newEnv();
    $repository = $this->newRepository('Alpha', 'ALPHA', 'alpha-short');
    $id = $repository->getID();

    $this->assertEqual(
      [
        self::SSH.'/source/alpha-short.git',
        self::SSH.'/diffusion/ALPHA/alpha-short.git',
        self::SSH."/diffusion/{$id}/alpha-short.git",
      ],
      phlab_clone_uris($repository));
  }

  public function testCallsignComesBeforeID(): void {
    $env = $this->newEnv();
    $repository = $this->newRepository('Beta', 'BETA', null);
    $id = $repository->getID();

    $this->assertEqual(
      [
        self::SSH.'/diffusion/BETA/beta.git',
        self::SSH."/diffusion/{$id}/beta.git",
      ],
      phlab_clone_uris($repository));
  }

  public function testIDAlone(): void {
    $env = $this->newEnv();
    $repository = $this->newRepository('Gamma', null, null);
    $id = $repository->getID();

    $this->assertEqual(
      [self::SSH."/diffusion/{$id}/gamma.git"],
      phlab_clone_uris($repository));
  }

  public function testObservedURIComesFirst(): void {
    $env = $this->newEnv();
    $repository = $this->newRepository('Delta', 'DELTA', null);
    $id = $repository->getID();

    $remote = 'git@git.example.com:delta.git';
    PhabricatorRepositoryURI::initializeNewURI()
      ->setRepositoryPHID($repository->getPHID())
      ->attachRepository($repository)
      ->setURI($remote)
      ->setIoType(PhabricatorRepositoryURI::IO_OBSERVE)
      ->save();
    $repository
      ->setHosted(false)
      ->setDetail('remote-uri', $remote)
      ->save();

    $this->assertEqual(
      [
        $remote,
        self::SSH.'/diffusion/DELTA/delta.git',
        self::SSH."/diffusion/{$id}/delta.git",
      ],
      phlab_clone_uris($repository));
  }

  private function newEnv(): PhabricatorScopedEnv {
    $env = PhabricatorEnv::beginScopedEnv();
    $env->overrideEnvConfig('phd.user', 'phd');
    $env->overrideEnvConfig('diffusion.ssh-user', 'diffusion');
    $env->overrideEnvConfig('diffusion.ssh-host', 'phabricator.example.com');
    $env->overrideEnvConfig('diffusion.allow-http-auth', false);

    return $env;
  }

  /**
   * A hosted Git repository with its builtin URIs saved, as
   * @{class:PhabricatorRepositoryEditor} saves them.
   */
  private function newRepository(
    string $name,
    ?string $callsign,
    ?string $short_name): PhabricatorRepository {

    $repository = PhabricatorRepository::initializeNewRepository(
      $this->generateNewTestUser())
      ->setVersionControlSystem(PhabricatorRepositoryType::REPOSITORY_TYPE_GIT)
      ->setName($name)
      ->setCallsign($callsign)
      ->setRepositorySlug($short_name)
      ->setHosted(true)
      ->save();

    foreach ($repository->newBuiltinURIs() as $uri) {
      $uri->save();
    }

    return $repository;
  }

}
