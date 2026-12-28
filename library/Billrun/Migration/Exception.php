<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2021 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * A migration failed. Thrown by Billrun_Migration_Base::abort().
 *
 * Base of the exceptions a migration raises on purpose. The subclasses name
 * conditions the migration runner can recover from
 * (Billrun_Migration_Exception_NotApplicable, Billrun_Migration_Exception_Error);
 * this class itself, like any other exception, is a failure the runner does
 * not recover from.
 *
 * @package  Migration
 */
class Billrun_Migration_Exception extends Exception {

}
