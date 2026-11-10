<?php

const RFID_CLAIMED_MESSAGE = 'This RFID card is already linked to another account. Please use your own card or contact an administrator.';

// The unique index is the final ownership check if another request claims the
// card after a form's availability lookup. Never hide other database failures.
function rfid_claim_execute(mysqli_stmt $statement): bool
{
    try {
        return $statement->execute();
    } catch (mysqli_sql_exception $error) {
        if ((int) $error->getCode() === 1062 && strpos($error->getMessage(), 'users_rfid_number_unique') !== false) {
            return false;
        }
        throw $error;
    }
}
