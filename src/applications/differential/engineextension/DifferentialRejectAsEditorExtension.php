<?php

/**
 * Refuses a `reject.as` with any other review action in the same edit, as
 * the web UI allows one action per comment. The revision editor would apply
 * both, so a "reject" alongside would request changes for every group after
 * all.
 */
final class DifferentialRejectAsEditorExtension
  extends PhabricatorEditorExtension {

  const EXTENSIONKEY = 'phlab.differential.reject-as';

  public function getExtensionName() {
    return pht('Request Changes As');
  }

  public function supportsObject(
    PhabricatorApplicationTransactionEditor $editor,
    PhabricatorApplicationTransactionInterface $object) {
    return ($object instanceof DifferentialRevision);
  }

  public function validateTransactions($object, array $xactions) {
    $reject_as_type = DifferentialRevisionRejectAsTransaction::TRANSACTIONTYPE;

    $action_types = array();
    foreach (DifferentialRevisionActionTransaction::loadAllActions() as $a) {
      $action_types[$a->getTransactionTypeConstant()] = true;
    }

    $reject_as = array();
    $actions = 0;
    foreach ($xactions as $xaction) {
      $type = $xaction->getTransactionType();
      if (!isset($action_types[$type])) {
        continue;
      }
      $actions++;
      if ($type === $reject_as_type) {
        $reject_as[] = $xaction;
      }
    }

    if (!$reject_as || $actions < 2) {
      return array();
    }

    $errors = array();
    foreach ($reject_as as $xaction) {
      $errors[] = $this->newInvalidTransactionError(
        $xaction,
        pht(
          '"reject.as" must be the only review action in an edit; this edit '.
          'has %s.',
          new PhutilNumber($actions)));
    }
    return $errors;
  }

}
