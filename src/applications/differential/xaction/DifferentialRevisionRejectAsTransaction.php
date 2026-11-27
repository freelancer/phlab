<?php

/**
 * `reject.as` in `differential.revision.edit`: request changes on behalf of
 * only the reviewers named.
 *
 * Upstream's "reject" requests changes for the caller and every reviewer they
 * have authority over, and it can't be narrowed: it offers no "Request changes
 * as" options, so `generateNewValue()` turns any list into `true`. A bot in a
 * project or package therefore overwrites a person's accept for that group,
 * and an accept for itself only (`accept.as`) can't put it back.
 *
 * This is "reject" with a list it keeps: each reviewer named must be yourself
 * or one you have authority over, and only those are set to "requested
 * changes". It is not offered in the web UI, and Conduit reports it as
 * "request-changes", as it does "reject".
 *
 * As with "reject", you always act for yourself: a bot that is a reviewer
 * only through a group becomes a user reviewer that requested changes, and
 * the group keeps its status.
 *
 * Unlike "reject", requesting changes again is not an error: it has no effect
 * when everyone named has already requested changes to the active diff, so a
 * comment in the same edit still posts. Upstream refuses the whole edit.
 *
 * It is its own transaction type, where `accept.as` reuses upstream's accept
 * with a list, so its rows need this class to render: without Phlab they
 * show as empty timeline entries.
 */
final class DifferentialRevisionRejectAsTransaction
  extends DifferentialRevisionReviewTransaction {

  const TRANSACTIONTYPE = 'differential.revision.reject.as';
  const ACTIONKEY = 'reject.as';

  // Replaces the action field upstream builds, which is a boolean and only
  // listed while the action is available. Like `accept.as`, this one is
  // always listed for Conduit, and validateAction() refuses it when it can't
  // apply.
  public function newEditField(
    DifferentialRevision $revision,
    PhabricatorUser $viewer) {

    return id(new PhabricatorDatasourceEditField())
      ->setKey($this->getRevisionActionKey())
      ->setLabel(pht('Request Changes As'))
      ->setDatasource(new DifferentialReviewerDatasource())
      ->setIsFormField(false)
      ->setTransactionType(self::TRANSACTIONTYPE)
      ->setCanApplyWithoutEditCapability(true)
      ->setDescription(
        pht('Request changes on behalf of the reviewers named.'))
      ->setConduitDescription(
        pht(
          'Request changes on behalf of only these reviewers: yourself, and '.
          'any project or package reviewer you have authority over. '.
          'Reviewers left out keep their status, so a list with only your '.
          'own PHID never overwrites a group another member accepted. '.
          '"reject" requests changes for all of them.'))
      ->setConduitTypeDescription(pht('List of reviewer PHIDs.'))
      ->setValue(array());
  }

  // Not offered in the web UI, which has "Request Changes".
  protected function getRevisionActionLabel(
    DifferentialRevision $revision,
    PhabricatorUser $viewer) {
    return null;
  }

  public function getIcon() {
    return 'fa-times-circle-o';
  }

  public function getColor() {
    return 'red';
  }

  protected function getRevisionActionOrder() {
    return 601;
  }

  public function getActionName() {
    return pht('Requested Changes');
  }

  public function generateOldValue($object) {
    $actor = $this->getActor();
    return $this->isViewerFullyRejected($object, $actor);
  }

  public function generateNewValue($object, $value) {
    return array_values(array_unique($value));
  }

  public function getTransactionHasEffect($object, $old, $new) {
    $diff_phid = $this->getActiveDiffPHID($object);
    $reviewers = $object->getReviewers();

    foreach ($new as $phid) {
      if (!isset($reviewers[$phid])) {
        return true;
      }
      if (!$reviewers[$phid]->isRejected($diff_phid)) {
        return true;
      }
    }

    return false;
  }

  public function applyExternalEffects($object, $value) {
    $status = DifferentialReviewerStatus::STATUS_REJECTED;
    $actor = $this->getActor();
    $this->applyReviewerEffect($object, $actor, $value, $status);
  }

  // The same rules as "reject".
  protected function validateAction($object, PhabricatorUser $viewer) {
    if ($object->isClosed()) {
      throw new Exception(
        pht(
          'You can not request changes to this revision because it has '.
          'already been closed. You can only request changes to open '.
          'revisions.'));
    }

    if ($this->isViewerRevisionAuthor($object, $viewer)) {
      throw new Exception(
        pht(
          'You can not request changes to this revision because you are the '.
          'revision author. You can only request changes to revisions you do '.
          'not own.'));
    }

    if ($object->isDraft() || !$object->getShouldBroadcast()) {
      throw new Exception(
        pht('You can not request changes to a draft revision.'));
    }
  }

  protected function validateOptionValue($object, $actor, array $value) {
    if (!$value) {
      throw new Exception(
        pht(
          'When requesting changes with "reject.as", you must name at least '.
          'one reviewer.'));
    }

    // The reviewers "reject" would act for: yourself, and every reviewer you
    // have authority over.
    $allowed = array(
      $actor->getPHID() => true,
    );
    foreach ($object->getReviewers() as $reviewer) {
      if ($reviewer->hasAuthority($actor)) {
        $allowed[$reviewer->getReviewerPHID()] = true;
      }
    }

    foreach ($value as $phid) {
      if (!isset($allowed[$phid])) {
        throw new Exception(
          pht(
            'Reviewer "%s" is not a valid reviewer which you have authority '.
            'to request changes on behalf of.',
            $phid));
      }
    }
  }

  public function getTitle() {
    return pht(
      '%s requested changes to this revision as %s reviewer(s): %s.',
      $this->renderAuthor(),
      phutil_count($this->getNewValue()),
      $this->renderHandleList($this->getNewValue()));
  }

  public function getTitleForFeed() {
    return pht(
      '%s requested changes to %s.',
      $this->renderAuthor(),
      $this->renderObject());
  }

  public function getTransactionTypeForConduit($xaction) {
    return 'request-changes';
  }

  public function getFieldValuesForConduit($object, $data) {
    return array();
  }

}
