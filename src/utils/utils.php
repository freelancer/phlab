<?php

/**
 * Get every URI that a repository can be cloned from, preferred URI first.
 *
 * There are several ways to reference clone URIs:
 * 1. short name: `/source/<name>.git`
 * 2. callsign: `/diffusion/<callsign>/<name>.git`
 * 3. ID: `/diffusion/<id>/...`
 * Receivers are configured to listen to only one of these forms, so something
 * could break if e.g. a repository which used to only have a call sign is
 * given a short name (the priority is as listed above,decided by Phabricator).
 *
 * So notify receivers with every clone URI, not only the preferred one.
 *
 * @param  PhabricatorRepository  Repository, with or without URIs attached.
 * @return list<string>           Clone URIs.
 */
function phlab_clone_uris(PhabricatorRepository $repository): array {
  // For a repository that isn't hosted, this is the URI that it observes.
  $uris = [$repository->getPublicCloneURI()];

  $clone_uris = (new PhabricatorRepositoryQuery())
    ->setViewer(PhabricatorUser::getOmnipotentUser())
    ->withPHIDs([$repository->getPHID()])
    ->needURIs(true)
    ->executeOne()
    ->getCloneURIs();

  foreach ($clone_uris as $clone_uri) {
    $uris[] = (string)$clone_uri->getEffectiveURI();
  }

  return array_values(array_unique(array_filter($uris, 'strlen')));
}

/**
 * Safely substitute variables into a string.
 *
 * This method was copied from
 * @{method:HarbormasterBuildStepImplementation::mergeVariables}.
 *
 * @param  callable  Name of a `vsprintf` function, such as @{function:vurisprintf}.
 * @param  string    User-provided pattern string containing `${variables}`.
 * @param  dict      List of available replacement variables.
 * @return string    String with variables replaced safely into it.
 */
function varsprintf(callable $function, string $pattern, array $variables): string {
  $regexp = '@\\$\\{(?<name>[a-z\\./_-]+)\\}@';

  $matches = [];
  preg_match_all($regexp, $pattern, $matches);

  $argv = array_map(
    function (string $name) use ($variables) {
      if (!array_key_exists($name, $variables)) {
        throw new Exception(pht("No such variable '%s'!", $name));
      }

      return $variables[$name];
    },
    $matches['name']);

  $pattern = str_replace('%', '%%', $pattern);
  $pattern = preg_replace($regexp, '%s', $pattern);

  return $function($pattern, $argv);
}
