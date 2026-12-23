<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2021 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * An expected error in a migration, thrown by Billrun_Migration_Base::error()
 * (or directly by a migration).
 *
 * The runner logs it, discards the config changes the migration made, does
 * not record its task code (so it is retried on the next invocation) and goes
 * on with the next migration. Any other exception thrown by a migration aborts
 * the whole run instead.
 *
 * @package  Migration
 */
class Billrun_Migration_Exception_Error extends Exception {

}
