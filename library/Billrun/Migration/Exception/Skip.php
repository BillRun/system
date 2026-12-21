<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2021 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * Thrown by Billrun_Migration_Base::skip().
 *
 * The runner discards the config changes the migration made, does not record
 * its task code (so it runs again on the next invocation) and goes on with the
 * next migration.
 *
 * @package  Migration
 */
class Billrun_Migration_Exception_Skip extends Exception {

}
