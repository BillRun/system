<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2021 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * An expected error: the migration cannot be applied (e.g. data it needs is
 * invalid), and the migrations after it do not depend on it. Thrown by
 * Billrun_Migration_Base::error(), or directly by a migration.
 *
 * @package  Migration
 */
class Billrun_Migration_Exception_Error extends Billrun_Migration_Exception {

}
