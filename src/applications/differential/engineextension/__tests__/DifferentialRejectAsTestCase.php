<?php

/**
 * `reject.as` in `differential.revision.edit`, against real storage: a
 * revision by an author, reviewed by a bot user, two projects the bot is a
 * member of and a third it is not. A person in groupA accepts first, as a
 * human reviewer does before a bot requests changes.
 */
final class DifferentialRejectAsTestCase
  extends PhabricatorTestCase {

  const RAW_DIFF = <<<'EODIFF'
diff --git a/src/Example.php b/src/Example.php
--- a/src/Example.php
+++ b/src/Example.php
@@ -1,3 +1,3 @@
 <?php
-echo 'a';
+echo 'b';
 return;
EODIFF;

  const ACCEPTED = DifferentialReviewerStatus::STATUS_ACCEPTED;
  const ADDED = DifferentialReviewerStatus::STATUS_ADDED;
  const REJECTED = DifferentialReviewerStatus::STATUS_REJECTED;

  protected function getPhabricatorTestCaseConfiguration(): array {
    return [
      self::PHABRICATOR_TESTCONFIG_BUILD_STORAGE_FIXTURES => true,
    ];
  }

  public function testTheTypeIsListedBesideReject(): void {
    $types = id(new DifferentialRevisionEditEngine())
      ->setViewer($this->generateNewTestUser())
      ->getConduitEditTypes();

    $this->assertTrue(isset($types['reject.as']), 'reject.as');
    $this->assertTrue(isset($types['reject']), 'reject');
    $this->assertEqual(
      'list<phid>',
      $types['reject.as']->getConduitParameterType()->getTypeName());
    $this->assertEqual(
      'bool',
      $types['reject']->getConduitParameterType()->getTypeName());
  }

  public function testRejectOverwritesTheGroupAPersonAccepted(): void {
    $f = $this->newFixture();

    $this->edit($f['bot'], $f['revision'], [
      ['type' => 'reject', 'value' => true],
    ]);

    $this->assertStatuses($f, [
      'person' => self::ACCEPTED,
      'bot' => self::REJECTED,
      'groupA' => self::REJECTED,
      'groupB' => self::REJECTED,
      'groupC' => self::ADDED,
    ]);
  }

  public function testSelfOnlyKeepsTheGroupAPersonAccepted(): void {
    $f = $this->newFixture();

    $this->reject($f, [$f['bot']->getPHID()]);

    $this->assertStatuses($f, [
      'person' => self::ACCEPTED,
      'bot' => self::REJECTED,
      'groupA' => self::ACCEPTED,
      'groupB' => self::ADDED,
      'groupC' => self::ADDED,
    ]);
    $this->assertEqual(
      'needs-revision',
      $this->loadRevision($f['author'], $f['revision']->getPHID())
        ->getStatus());
  }

  public function testOnlyTheChosenGroupsAreRejected(): void {
    $f = $this->newFixture();

    $this->reject($f, [$f['bot']->getPHID(), $f['groupB']->getPHID()]);

    $this->assertStatuses($f, [
      'bot' => self::REJECTED,
      'groupA' => self::ACCEPTED,
      'groupB' => self::REJECTED,
    ]);
  }

  public function testSelfAcceptAfterSelfRejectLeavesTheGroupAccepted(): void {
    $f = $this->newFixture();
    $bot = [$f['bot']->getPHID()];

    $this->reject($f, $bot);
    $this->edit($f['bot'], $f['revision'], [
      ['type' => 'accept.as', 'value' => $bot],
    ]);

    $this->assertStatuses($f, [
      'person' => self::ACCEPTED,
      'bot' => self::ACCEPTED,
      'groupA' => self::ACCEPTED,
      'groupB' => self::ADDED,
    ]);
  }

  public function testTheTransactionKeepsTheList(): void {
    $f = $this->newFixture();

    $result = $this->reject($f, [$f['bot']->getPHID()]);

    $xaction = id(new DifferentialTransactionQuery())
      ->setViewer($f['bot'])
      ->withPHIDs([$result['transactions'][0]['phid']])
      ->executeOne();
    $this->assertEqual(
      DifferentialRevisionRejectAsTransaction::TRANSACTIONTYPE,
      $xaction->getTransactionType());
    $this->assertEqual([$f['bot']->getPHID()], $xaction->getNewValue());
  }

  public function testConduitReportsItAsRequestChanges(): void {
    $f = $this->newFixture();

    $this->reject($f, [$f['bot']->getPHID()]);

    $result = $this->call($f['author'], 'transaction.search', [
      'objectIdentifier' => $f['revision']->getPHID(),
    ]);
    $types = ipull($result['data'], 'type');
    $this->assertTrue(
      in_array('request-changes', $types, true),
      'request-changes in '.implode(', ', array_filter($types)));
  }

  public function testItIsNotOfferedInTheWebUI(): void {
    $f = $this->newFixture();

    // The fields the edit engine builds, one per loaded action, for the
    // revision as it loads it.
    $revision = id(new DifferentialRevisionQuery())
      ->setViewer($f['bot'])
      ->withPHIDs([$f['revision']->getPHID()])
      ->needActiveDiffs(true)
      ->needReviewers(true)
      ->needReviewerAuthority(true)
      ->executeOne();
    $fields = [];
    foreach (DifferentialRevisionActionTransaction::loadAllActions() as $key =>
      $action) {
      $fields[$key] = $action->newEditField($revision, $f['bot']);
    }

    $this->assertTrue(
      $fields['reject']->getCommentActionLabel() !== null,
      'reject is offered');
    $this->assertEqual(null, $fields['reject.as']->getCommentActionLabel());
    $this->assertFalse($fields['reject.as']->getIsFormField(), 'not a form');
  }

  public function testRequestingChangesAgainHasNoEffect(): void {
    $f = $this->newFixture();
    $bot = [$f['bot']->getPHID()];

    $this->reject($f, $bot);
    $result = $this->edit($f['bot'], $f['revision'], [
      ['type' => 'comment', 'value' => 'Still missing a test.'],
      ['type' => 'reject.as', 'value' => $bot],
    ]);

    // Only the comment is applied; plain "reject" refuses the whole edit.
    $this->assertEqual(1, count($result['transactions']));
    $this->assertEqual(
      ['request-changes', 'comment'],
      array_values(array_intersect(
        $this->conduitTypes($f),
        ['request-changes', 'comment'])),
      'one request-changes, then the comment');
    $this->assertStatuses($f, [
      'bot' => self::REJECTED,
      'groupA' => self::ACCEPTED,
    ]);
  }

  public function testAddingAGroupAfterYourselfStillHasAnEffect(): void {
    $f = $this->newFixture();

    $this->reject($f, [$f['bot']->getPHID()]);
    $this->reject($f, [$f['bot']->getPHID(), $f['groupB']->getPHID()]);

    $this->assertStatuses($f, [
      'bot' => self::REJECTED,
      'groupA' => self::ACCEPTED,
      'groupB' => self::REJECTED,
    ]);
  }

  public function testPlainRejectAfterwardsStillCoversEveryGroup(): void {
    $f = $this->newFixture();

    $this->reject($f, [$f['bot']->getPHID()]);
    $this->reject($f, [$f['groupB']->getPHID()]);
    $this->edit($f['bot'], $f['revision'], [
      ['type' => 'comment', 'value' => 'Blocking for the group.'],
      ['type' => 'reject', 'value' => true],
    ]);

    $this->assertStatuses($f, [
      'bot' => self::REJECTED,
      'groupA' => self::REJECTED,
      'groupB' => self::REJECTED,
    ]);
  }

  public function testABotReviewingOnlyThroughAGroupBecomesAUserReviewer():
    void {

    $f = $this->newFixture();
    $member = $this->generateNewTestUser();
    $this->call($f['author'], 'project.edit', [
      'objectIdentifier' => $f['groupB']->getPHID(),
      'transactions' => [
        ['type' => 'members.add', 'value' => [$member->getPHID()]],
      ],
    ]);

    $this->edit($member, $f['revision'], [
      ['type' => 'reject.as', 'value' => [$member->getPHID()]],
    ]);

    $reviewers = $this->loadRevision($f['author'], $f['revision']->getPHID())
      ->getReviewers();
    $this->assertEqual(
      self::REJECTED,
      $reviewers[$member->getPHID()]->getReviewerStatus(),
      'member');
    $this->assertStatuses($f, [
      'groupA' => self::ACCEPTED,
      'groupB' => self::ADDED,
    ]);
  }

  public function testACommentGoesInTheSameEdit(): void {
    $f = $this->newFixture();

    $this->edit($f['bot'], $f['revision'], [
      ['type' => 'comment', 'value' => 'Please add a test.'],
      ['type' => 'reject.as', 'value' => [$f['bot']->getPHID()]],
    ]);

    $this->assertStatuses($f, [
      'bot' => self::REJECTED,
      'groupA' => self::ACCEPTED,
      'groupB' => self::ADDED,
    ]);
  }

  public function testReviewersYouCannotActForAreRefused(): void {
    $f = $this->newFixture();
    $bot = $f['bot']->getPHID();

    $not_valid = 'not a valid reviewer';
    $refused = [
      'empty list' => [[], 'at least one reviewer'],
      'group the bot is not in' => [
        [$bot, $f['groupC']->getPHID()],
        $not_valid,
      ],
      'another user reviewer' => [[$f['person']->getPHID()], $not_valid],
      'the author' => [[$f['author']->getPHID()], $not_valid],
      'a user who is not a reviewer' => [
        [$this->generateNewTestUser()->getPHID()],
        $not_valid,
      ],
    ];

    foreach ($refused as $label => $case) {
      $this->assertValidationError($f, [
        ['type' => 'reject.as', 'value' => $case[0]],
      ], $case[1], $label);
    }

    $this->assertStatuses($f, [
      'person' => self::ACCEPTED,
      'bot' => self::ADDED,
      'groupA' => self::ACCEPTED,
      'groupB' => self::ADDED,
      'groupC' => self::ADDED,
    ]);
  }

  public function testOtherReviewActionsInTheSameEditAreRefused(): void {
    $f = $this->newFixture();
    $bot = [$f['bot']->getPHID()];

    $refused = [
      'with reject' => [
        ['type' => 'reject.as', 'value' => $bot],
        ['type' => 'reject', 'value' => true],
      ],
      'reject first' => [
        ['type' => 'reject', 'value' => true],
        ['type' => 'reject.as', 'value' => $bot],
      ],
      'with accept.as' => [
        ['type' => 'reject.as', 'value' => $bot],
        ['type' => 'accept.as', 'value' => $bot],
      ],
      'twice' => [
        ['type' => 'reject.as', 'value' => $bot],
        ['type' => 'reject.as', 'value' => [$f['groupB']->getPHID()]],
      ],
    ];

    foreach ($refused as $label => $xactions) {
      $this->assertValidationError(
        $f,
        $xactions,
        'must be the only review action',
        $label);
    }

    $this->assertStatuses($f, [
      'bot' => self::ADDED,
      'groupA' => self::ACCEPTED,
      'groupB' => self::ADDED,
    ]);
  }

  public function testItNeedsWhatRejectNeeds(): void {
    $f = $this->newFixture();

    // The author can not request changes to their own revision, either way.
    foreach (['reject.as' => [$f['author']->getPHID()], 'reject' => true] as
      $type => $value) {
      $this->assertValidationError(
        $f,
        [['type' => $type, 'value' => $value]],
        'you are the revision author',
        pht('%s refuses the author', $type),
        $f['author']);
    }

    // Nor to a closed revision.
    $this->edit($f['author'], $f['revision'], [
      ['type' => 'abandon', 'value' => true],
    ]);
    $this->assertValidationError(
      $f,
      [['type' => 'reject.as', 'value' => [$f['bot']->getPHID()]]],
      'already been closed',
      'abandoned');

    $this->assertStatuses($f, [
      'bot' => self::ADDED,
      'groupA' => self::ACCEPTED,
    ]);
  }

  public function testPlainHTTPParametersAreParsed(): void {
    $f = $this->newFixture();

    // As a form-encoded call (curl --data-urlencode) arrives.
    $this->call($f['bot'], 'differential.revision.edit', [
      'objectIdentifier' => 'D'.$f['revision']->getID(),
      'transactions' => [
        ['type' => 'reject.as', 'value' => [$f['bot']->getPHID()]],
      ],
    ], false);

    $this->assertStatuses($f, [
      'bot' => self::REJECTED,
      'groupA' => self::ACCEPTED,
      'groupB' => self::ADDED,
    ]);
  }

  /**
   * Reviewers: a person in groupA, the bot (in groupA and groupB), and
   * groupA, groupB and groupC (the bot is not in groupC). The person has
   * accepted, which accepts for groupA.
   */
  private function newFixture(): array {
    $author = $this->generateNewTestUser();
    $person = $this->generateNewTestUser();
    $bot = $this->generateNewTestUser();

    $fixture = [
      'author' => $author,
      'person' => $person,
      'bot' => $bot,
      'groupA' => $this->newProject($author, [$person, $bot]),
      'groupB' => $this->newProject($author, [$bot]),
      'groupC' => $this->newProject($author, []),
    ];

    $changes = id(new ArcanistDiffParser())->parseDiff(self::RAW_DIFF);
    $diff = DifferentialDiff::newFromRawChanges($author, $changes)
      ->setLintStatus(DifferentialLintStatus::LINT_AUTO_SKIP)
      ->setUnitStatus(DifferentialUnitStatus::UNIT_AUTO_SKIP)
      ->attachRevision(null)
      ->save();

    $reviewers = [
      $person->getPHID(),
      $bot->getPHID(),
      $fixture['groupA']->getPHID(),
      $fixture['groupB']->getPHID(),
      $fixture['groupC']->getPHID(),
    ];

    $result = $this->call($author, 'differential.revision.edit', [
      'transactions' => [
        ['type' => 'update', 'value' => $diff->getPHID()],
        ['type' => 'title', 'value' => 'Reject as fixture'],
        ['type' => 'testPlan', 'value' => 'Fixture.'],
        ['type' => 'reviewers.add', 'value' => $reviewers],
      ],
    ]);

    $fixture['revision'] = $this->loadRevision(
      $author,
      $result['object']['phid']);

    if ($fixture['revision']->isDraft()) {
      $this->edit($author, $fixture['revision'], [
        ['type' => 'request-review', 'value' => true],
      ]);
    }

    $this->edit($person, $fixture['revision'], [
      ['type' => 'accept', 'value' => true],
    ]);

    $fixture['revision'] = $this->loadRevision(
      $author,
      $result['object']['phid']);

    $this->assertFalse($fixture['revision']->isDraft(), 'fixture is public');
    $this->assertStatuses($fixture, [
      'person' => self::ACCEPTED,
      'groupA' => self::ACCEPTED,
      'groupB' => self::ADDED,
    ]);

    return $fixture;
  }

  private function newProject(PhabricatorUser $creator, array $members) {
    $xactions = [
      [
        'type' => 'name',
        'value' => 'Group '.Filesystem::readRandomCharacters(8),
      ],
    ];
    if ($members) {
      $xactions[] = [
        'type' => 'members.add',
        'value' => mpull($members, 'getPHID'),
      ];
    }

    $result = $this->call($creator, 'project.edit', [
      'transactions' => $xactions,
    ]);

    return id(new PhabricatorProjectQuery())
      ->setViewer($creator)
      ->withPHIDs([$result['object']['phid']])
      ->executeOne();
  }

  private function loadRevision(
    PhabricatorUser $viewer,
    string $phid): DifferentialRevision {

    return id(new DifferentialRevisionQuery())
      ->setViewer($viewer)
      ->withPHIDs([$phid])
      ->needActiveDiffs(true)
      ->needReviewers(true)
      ->executeOne();
  }

  private function reject(array $fixture, array $reviewer_phids): array {
    return $this->edit($fixture['bot'], $fixture['revision'], [
      ['type' => 'reject.as', 'value' => $reviewer_phids],
    ]);
  }

  private function edit(
    PhabricatorUser $user,
    DifferentialRevision $revision,
    array $xactions): array {

    return $this->call($user, 'differential.revision.edit', [
      'objectIdentifier' => 'D'.$revision->getID(),
      'transactions' => $xactions,
    ]);
  }

  private function assertStatuses(array $fixture, array $expect): void {
    $revision = $this->loadRevision(
      $fixture['author'],
      $fixture['revision']->getPHID());
    $reviewers = $revision->getReviewers();

    foreach ($expect as $key => $status) {
      $phid = $fixture[$key]->getPHID();
      $this->assertTrue(
        isset($reviewers[$phid]),
        pht('%s is a reviewer', $key));
      $this->assertEqual(
        $status,
        $reviewers[$phid]->getReviewerStatus(),
        $key);
    }
  }

  private function assertValidationError(
    array $fixture,
    array $xactions,
    string $message,
    string $label,
    ?PhabricatorUser $user = null): void {

    $caught = null;
    try {
      $this->edit(
        $user ? $user : $fixture['bot'],
        $fixture['revision'],
        $xactions);
    } catch (PhabricatorApplicationTransactionValidationException $ex) {
      $caught = $ex;
    }

    $this->assertTrue($caught !== null, $label);
    if ($caught) {
      $errors = implode(' | ', $caught->getErrorMessages());
      $this->assertTrue(
        strpos($errors, $message) !== false,
        pht('%s: expected "%s" in: %s', $label, $message, $errors));
    }
  }

  // The Conduit types of the revision's transactions, oldest first.
  private function conduitTypes(array $fixture): array {
    $result = $this->call($fixture['author'], 'transaction.search', [
      'objectIdentifier' => $fixture['revision']->getPHID(),
    ]);
    return array_reverse(ipull($result['data'], 'type'));
  }

  private function call(
    PhabricatorUser $user,
    string $method,
    array $params,
    $strict = true) {

    return id(new ConduitCall($method, $params, $strict))
      ->setUser($user)
      ->execute();
  }

}
