import { apiBillRun, apiBillRunErrorHandler, apiBillRunSuccessHandler } from '../common/Api';
import {
  pushToCycleQueueQuery,
  pushToConfirmQueueQuery,
  getWorkersQuery,
  getRunCycleQuery,
  getResetCycleQuery,
  getConfirmCycleInvoiceQuery,
  getConfirmCycleAllQuery,
  getChargeAllCycleQuery,
  getConfirmationOperationAllQuery,
  getConfirmationOperationInvoiceQuery,
  getCyclesScheduleQuery,
  getCycleCancelQuery,
  getAdjustInvoiceQuery,
} from '../common/ApiQueries';
import { startProgressIndicator, finishProgressIndicator } from './progressIndicatorActions';
import moment from 'moment';
import { getConfig } from '../common/Util';
import { getList } from '@/actions/listActions';

export const runBillingCycle = (billrunKey, rerun = false) => (dispatch) => { // eslint-disable-line import/prefer-default-export
  dispatch(startProgressIndicator());
  const query = getRunCycleQuery(billrunKey, rerun);
  return apiBillRun(query)
    .then(success => dispatch(apiBillRunSuccessHandler(success, 'Cycle started successfully!')))
    .catch(error => dispatch(apiBillRunErrorHandler(error, 'Error running cycle')));
};

// eslint-disable-next-line max-len
export const runBillingCycleWithWorkers = (billrunKey, include_aids = [], exclude_aids = [], schedule = null) => (dispatch) => { // eslint-disable-line import/prefer-default-export
  dispatch(startProgressIndicator());

  const apiDateTimeFormat = getConfig('apiDateTimeFormat', '');
  let scheduler = false;

  if (schedule) {
    const scheduleDate = moment(schedule);
    if (moment.isMoment(scheduleDate) && scheduleDate.isValid()) {
      scheduler = scheduleDate.utc().format(apiDateTimeFormat);
    }
  }

  const query = pushToCycleQueueQuery(
    billrunKey,
    include_aids,
    exclude_aids,
    scheduler
  );

  const successMessage = scheduler
    ? 'Cycle scheduled successfully!'
    : 'Cycle started successfully!';

  return apiBillRun(query)
    .then(success => dispatch(apiBillRunSuccessHandler(success, successMessage)))
    .catch(error => dispatch(apiBillRunErrorHandler(error, 'Error running cycle')));
};

export const runResetCycle = billrunKey => (dispatch) => { // eslint-disable-line import/prefer-default-export
  dispatch(startProgressIndicator());
  const query = getResetCycleQuery(billrunKey);
  return apiBillRun(query)
    .then(success => dispatch(apiBillRunSuccessHandler(success, 'Cycle reseted successfully!')))
    .catch(error => dispatch(apiBillRunErrorHandler(error, 'Error resetting cycle')));
};

export const confirmCycleInvoice = (billrunKey, invoiceId) => (dispatch) => {
  dispatch(startProgressIndicator());
  const query = getConfirmCycleInvoiceQuery(billrunKey, invoiceId);
  return apiBillRun(query)
    .then(success => dispatch(apiBillRunSuccessHandler(success, 'Confirming invoice...')))
    .catch(error => dispatch(apiBillRunErrorHandler(error, 'Error confirming invoice')));
};

export const adjustCycleInvoice = (
  aid,
  billrunKey,
  creditLines,
) => dispatch => {
  dispatch(startProgressIndicator());

  const query = getAdjustInvoiceQuery(aid, billrunKey, creditLines);

  return apiBillRun(query)
    .then(success => dispatch(apiBillRunSuccessHandler(success)))
    .catch(error =>
      dispatch(apiBillRunErrorHandler(error, 'Error adjusting invoice'))
    );
};

export const confirmCycle = billrunKey => (dispatch) => {
  dispatch(startProgressIndicator());
  const query = getConfirmCycleAllQuery(billrunKey);
  return apiBillRun(query)
    .then(success => dispatch(apiBillRunSuccessHandler(success, 'Confirming cycle...')))
    .catch(error => dispatch(apiBillRunErrorHandler(error, 'Error confirming cycle')));
};

export const confirmCycleWithWorkers = (billrunKey, include_aids, exclude_aids) => (dispatch) => {
  dispatch(startProgressIndicator());
  const query = pushToConfirmQueueQuery(billrunKey, include_aids, exclude_aids);
  return apiBillRun(query)
    .then(success => dispatch(apiBillRunSuccessHandler(success, 'Confirming cycle...')))
    .catch(error => dispatch(apiBillRunErrorHandler(error, 'Error confirming cycle')));
};

export const chargeAllCycle = () => (dispatch) => {
  dispatch(startProgressIndicator());
  const query = getChargeAllCycleQuery();
  return apiBillRun(query)
    .then(success => dispatch(apiBillRunSuccessHandler(success, 'Charged all success!')))
    .catch(error => dispatch(apiBillRunErrorHandler(error, 'Error charging all')));
};

export const getConfirmationAllStatus = () => (dispatch) => {
  dispatch(startProgressIndicator());
  const query = getConfirmationOperationAllQuery();
  return apiBillRun(query)
    .then(success => dispatch(apiBillRunSuccessHandler(success)))
    .catch(error => dispatch(apiBillRunErrorHandler(error, 'Cannot get cycle confirmation status')));
};

export const getConfirmationInvoicesStatus = invoiceIds => (dispatch) => {
  dispatch(startProgressIndicator());
  const queries = [];
  invoiceIds.forEach(invoiceId => queries.push(getConfirmationOperationInvoiceQuery(invoiceId)));
  return apiBillRun(queries)
    .then((success) => {
      dispatch(finishProgressIndicator());
      return ({ status: 1, data: success.data });
    })
    .catch(error => dispatch(apiBillRunErrorHandler(error, 'Cannot get invoice confirmation status')));
};

export const getCyclesSchedule = () => dispatch =>
  dispatch(getList('cycles_schedule', getCyclesScheduleQuery()));

export const cancelCycleSchedule = jobMd5 => (dispatch) =>
  apiBillRun(getCycleCancelQuery(jobMd5))
    .then((success) => {
      dispatch(apiBillRunSuccessHandler(success, 'Cycle schedule cancelled'));
      return dispatch(getList('cycles_schedule', getCyclesScheduleQuery()));
    })
    .catch(error =>
      dispatch(apiBillRunErrorHandler(error, 'Error cancelling cycle schedule'))
    );

export const getWorkersStatus = () => (dispatch) => {
  dispatch(startProgressIndicator());
  return apiBillRun(getWorkersQuery())
    .then((success) => {
      dispatch(finishProgressIndicator());
      return true;
    })
    .catch((error) => {
      dispatch(finishProgressIndicator());
      return false;
    });
};
