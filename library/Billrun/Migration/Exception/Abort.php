<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2021 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * Thrown by Billrun_Migration_Base::abort().
 *
 * The runner treats it like any unexpected exception thrown by a migration:
 * it discards the config changes the aborted migration made, does not record
 * its task code, saves what the migrations before it did, and stops: no later
 * migration runs and the exception is re-thrown, so the command exits with an
 * error (and a container start with DB_INIT=1 fails). The dedicated class
 * only marks the abort as intended.
 *
 * @package  Migration
 */
class Billrun_Migration_Exception_Abort extends Exception {

}
