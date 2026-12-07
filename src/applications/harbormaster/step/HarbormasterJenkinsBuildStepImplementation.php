<?php

final class HarbormasterJenkinsBuildStepImplementation
  extends HarbormasterBuildStepImplementation {

  public function getName() {
    return pht('Build with Jenkins');
  }

  public function getGenericDescription() {
    return pht('Trigger a build in Jenkins.');
  }

  public function getBuildStepGroupKey() {
    return HarbormasterExternalBuildStepGroup::GROUPKEY;
  }

  public function getDescription() {
    return pht('Run a build in Jenkins.');
  }

  public function getEditInstructions() {
    return pht(<<<EOTEXT
To build **commits** with Jenkins:

  - You must configure a Jenkins pipeline for that repository; and
  - The pipeline's remote must be one of the repository's clone URIs.
EOTEXT
    );
  }

  public function execute(
    HarbormasterBuild $build,
    HarbormasterBuildTarget $build_target) {

    if (PhabricatorEnv::getEnvConfig('phabricator.silent')) {
      $this->logSilencedCall($build, $build_target, pht('Jenkins'));
      throw new HarbormasterBuildFailureException();
    }

    $buildable = $build->getBuildable();
    $object = $buildable->getBuildableObject();

    if (!($object instanceof PhabricatorRepositoryCommit)) {
      throw new Exception(
        pht('This object does not support builds with Jenkins.'));
    }

    $branches = $this->getBranches($object);

    if (!$branches) {
      throw new Exception(
        pht(
          'Commit "%s" is not an ancestor of any branch head, so it can not '.
          'be built with Jenkins.',
          $object->getCommitIdentifier()));
    }

    // Jenkins can be configured with any one of the clone URIs.
    // Make a request for all URIs, not only the preferred one.
    $futures = array();
    foreach (phlab_clone_uris($object->getRepository()) as $clone_uri) {
      $uri = id(new PhutilURI($this->getSetting('uri')))
        ->setPath('/git/notifyCommit')
        ->setQueryParams(
          array(
            'url'      => $clone_uri,
            'commit'   => $object->getCommitIdentifier(),
            'branches' => implode(',', $branches),
          ));

      $futures[] = id(new HTTPSFuture($uri))
        ->setMethod('GET')
        ->setTimeout(60);
    }

    $this->resolveFutures($build, $build_target, $futures);

    $failed = false;
    foreach ($futures as $future) {
      $this->logHTTPResponse($build, $build_target, $future, pht('Jenkins'));

      list($status) = $future->resolve();
      $failed = $failed || $status->isError();
    }

    if ($failed) {
      throw new HarbormasterBuildFailureException();
    }
  }

  public function getFieldSpecifications() {
    return array(
      'uri' => array(
        'name'     => pht('Jenkins URL'),
        'type'     => 'text',
        'required' => true,
      ),
    );
  }

  private function getBranches(PhabricatorRepositoryCommit $commit) : array {
    $repository = $commit->getRepository();
    $viewer = PhabricatorUser::getOmnipotentUser();

    $branches = DiffusionQuery::callConduitWithDiffusionRequest(
      $viewer,
      DiffusionRequest::newFromDictionary(
        [
          'repository' => $repository,
          'user'       => $viewer,
        ]),
      'diffusion.branchquery',
      [
        'contains'   => $commit->getCommitIdentifier(),
        'branch'     => null,
      ]);

    return ipull($branches, 'shortName');
  }
}
