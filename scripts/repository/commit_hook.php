#!/usr/bin/env php
<?php

require_once __DIR__.'/../../../phabricator/scripts/__init_script__.php';

$args = new PhutilArgumentParser($argv);
$args->setTagline(pht('Git post-receive hook'));
$args->setSynopsis(<<<EOHELP
**commit_hook.php** [__options__]
    A Git post-receive hook that makes a HTTP GET request for pushes to
    non-tracked branches, once for each URI the repository can be cloned
    from.
EOHELP
  );
$args->parseStandardArguments();
$args->parse(
  [
    [
      'name'  => 'url',
      'param' => 'template',
      'help'  => pht(
        'The URL to make a HTTP request to. `%s` is replaced by each of the '.
        'repository\'s clone URIs in turn.',
        '${repository.uri}'),
    ],
  ]);

$console = PhutilConsole::getConsole();

// TODO: We //should// use `PhabricatorRepositoryQuery` here, but
// `PhabricatorRepositoryQuery` doesn't expose a `withLocalPaths` method.
$cwd = getcwd();
$repository = (new PhabricatorRepository())->loadOneWhere(
  'localPath IN (%Ls)',
  [
    $cwd,
    $cwd.'/',
  ]);

if ($repository === null) {
  throw new PhutilArgumentUsageException(
    pht(
      'Unable to determine the repository from the current '.
      'working directory ("%s")!',
      $cwd));
}

if (PhabricatorEnv::getEnvConfig('phabricator.silent')) {
  return 0;
}

// Don't do anything for non-hosted repositories.
if (!$repository->isHosted()) {
  return 0;
}

$stdin = @file_get_contents('php://stdin');
if ($stdin === false) {
  throw new PhutilArgumentUsageException(pht('Failed to read stdin!'));
}

// There are several ways to reference clone URIs:
// - short name: `/source/<name>.git`
// - callsign: `/diffusion/<callsign>/<name>.git`
// - ID: `/diffusion/<id>/...`
// Receivers are configured to listen to only one of these forms, so something could break
// if e.g. a repository which used to only have a call sign is given a short name
// (the priority is decided by Phabricator)
//
// So make a request for every clone URI, not only the preferred one.
$clone_uris = (new PhabricatorRepositoryQuery())
  ->setViewer(PhabricatorUser::getOmnipotentUser())
  ->withPHIDs([$repository->getPHID()])
  ->needURIs(true)
  ->executeOne()
  ->getCloneURIs();
$clone_uris = array_unique(
  array_map(
    function (PhabricatorRepositoryURI $uri): string {
      return (string)$uri->getEffectiveURI();
    },
    $clone_uris));

$futures = [];
foreach (phutil_split_lines($stdin, false) as $line) {
  list($old_commit, $new_commit, $ref) = explode(' ', $line, 3);

  if (!preg_match('(^refs/heads/)', $ref)) {
    continue;
  }

  // This commit hook is only needed for untracked branches. Tracked branches
  // should use a Herald rule in order to trigger a Harbormaster build.
  $branch = preg_replace('(^refs/heads/)', '', $ref);
  if ($repository->shouldTrackBranch($branch)) {
    continue;
  }

  foreach ($clone_uris as $clone_uri) {
    // See @{method:PhabricatorRepositoryCommit::getBuildVariables}.
    $variables = [
      'branch'         => $branch,
      'commit'         => $new_commit,
      'repository.uri' => $clone_uri,
    ];

    $uri = varsprintf('vurisprintf', $args->getArg('url'), $variables);
    $uri = new PhutilURI($uri);

    $futures[] = (new HTTPSFuture($uri))
      ->setMethod('GET')
      ->setTimeout(10);
  }
}

// The push waits for this hook, so make the requests in parallel.
foreach ((new FutureIterator($futures))->limit(8) as $future) {
  list($status, $body, $headers) = $future->resolve();

  if (strlen($body) > 0) {
    $console->writeOut("%s\n", $body);
  }
}
