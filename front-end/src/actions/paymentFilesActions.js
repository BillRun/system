import { List, Map, fromJS } from 'immutable';
import { validateMandatoryField } from '@/actions/entityActions';
import { setFormModalError } from './guiStateActions/pageActions';
import { getList, clearList } from '@/actions/listActions';
import { clearItems, setListPage, clearNextPage } from '@/actions/entityListActions';
import { apiBillRun, apiBillRunErrorHandler, apiBillRunSuccessHandler } from '../common/Api';
import {
  runningPaymentFilesListQuery,
  runningResponsePaymentFilesListQuery,
  runningRequestPaymentFilesListQuery,
  batchPaymentFilesListQuery,
  sendGenerateNewFileQuery,
  sendTransactionsReceiveFileQuery,
  cancelTransactionsRequestFileQuery,
  handleAcceptPendingPaymentsQuery,
  handleRejectPendingPaymentsQuery,
  generateReversalsFileQuery,
} from '@/common/ApiQueries';
import { showDanger } from './alertsActions';

export const actions = {
  SET_FILE_TYPE: 'SET_FILE_TYPE',
  SET_PAYMENT_GATEWAY: 'SET_PAYMENT_GATEWAY',
  CLEAR: 'CLEAR',
};

export const setFileType = (value, source) => ({
  type: actions.SET_FILE_TYPE,
  value,
  source,
});

export const setPaymentGateway = (value, source) => ({
  type: actions.SET_PAYMENT_GATEWAY,
  value,
  source,
});

export const clear = () => ({
  type: actions.CLEAR,
});

// Request
export const getRunningRequestPaymentFiles = (paymentGateway, fileType, source) => (dispatch) => 
  dispatch(getList('request_payment_running_files_list', runningRequestPaymentFilesListQuery(paymentGateway, fileType)));

export const cleanRunningRequestPaymentFiles = () => (dispatch) => 
  dispatch(clearList('request_payment_running_files_list'));

export const cleanRequestPaymentFilesTable = () => (dispatch) => {
  dispatch(clearItems('payments_transactions_request_files'));
  dispatch(setListPage('payments_transactions_request_files', 0));
  dispatch(clearNextPage('payments_transactions_request_files'));
}

// fetch the per-file log records of one batch (rows nested under an expanded batch row)
export const getBatchPaymentFiles = (batchId, project = {}) => (dispatch) =>
  apiBillRun(batchPaymentFilesListQuery(batchId, project))
    .then((success) => {
      const details = (((success.data || [])[0] || {}).data || {}).details || [];
      return Promise.resolve(fromJS(details));
    })
    .catch((error) => {
      dispatch(apiBillRunErrorHandler(error, 'Error loading the batch files'));
      return Promise.reject();
    });

// Response
export const getRunningResponsePaymentFiles = (paymentGateway, fileType) => (dispatch) => 
    dispatch(getList('response_payment_running_files_list', runningResponsePaymentFilesListQuery(paymentGateway, fileType)));

export const cleanRunningResponsePaymentFiles = () => (dispatch) => 
  dispatch(clearList('response_payment_running_files_list'));

export const cleanResponsePaymentFilesTable = () => (dispatch) => {
  dispatch(clearItems('payments_transactions_response_files'));
  dispatch(setListPage('payments_transactions_response_files', 0));
  dispatch(clearNextPage('payments_transactions_response_files'));
}
  
// Payments
export const cleanRunningPaymentFiles = () => (dispatch) => 
  dispatch(clearList('payment_running_files_list'));

export const getRunningPaymentFiles = (paymentGateway, fileType) => (dispatch) => 
  dispatch(getList('payment_running_files_list', runningPaymentFilesListQuery(paymentGateway, fileType)));

export const cleanPaymentFilesTable = () => (dispatch) => {
  dispatch(clearItems('payments_files'));
  dispatch(setListPage('payments_files', 0));
  dispatch(clearNextPage('payments_files'));
}

export const validateGeneratePaymentFile = (paymentFile) => (dispatch) => {
  let isValid = true;
	const values = paymentFile.get('values', Map());
  const data = paymentFile.get('fields', List());
  data.forEach(field => {
    if (field.get('display', false) && field.get('editable', false)) {
      const path = field.get('field_name', '');
      const path_array = path.split('.').filter(part => part !== '');
      if (values.hasIn(path_array)) {
        const value = values.getIn(path_array)
        const hasError = validateMandatoryField(value, field)
        if (hasError !== true) {
          isValid = false;
          dispatch(setFormModalError(path, hasError));
        }
      }
    }
  });
  return isValid;
}

export const sendGenerateNewFile = (paymentGateway, fileType, data) => (dispatch) => {
  const query = sendGenerateNewFileQuery(paymentGateway, fileType, data);
  const successMessage = 'File creation initiated';
  return apiBillRun(query)
    .then(success => dispatch(apiBillRunSuccessHandler(success, successMessage)))
    .catch(error => {
      dispatch(apiBillRunErrorHandler(error, 'Error'));
      return Promise.reject();
    });
}

export const cancelTransactionsRequestFile = (logStamp, paymentGateway) => (dispatch) => {
  const query = cancelTransactionsRequestFileQuery(logStamp, paymentGateway);
  return apiBillRun(query)
    .then(success => dispatch(apiBillRunSuccessHandler(success, 'File cancellation initiated')))
    .catch(error => {
      dispatch(apiBillRunErrorHandler(error, 'Error cancelling file'));
      return Promise.reject();
    });
}

const pendingPaymentsOperations = {
  approve: { query: handleAcceptPendingPaymentsQuery, label: 'Approving' },
  reject: { query: handleRejectPendingPaymentsQuery, label: 'Rejecting' },
};

export const sendHandlePendingPayments = (logStamp, operation) => (dispatch) => {
  if (!Object.prototype.hasOwnProperty.call(pendingPaymentsOperations, operation)) {
    dispatch(showDanger(`Unknown pending payments operation: ${operation}`));
    return Promise.reject();
  }
  const query = pendingPaymentsOperations[operation].query(logStamp);
  return apiBillRun(query)
    .then((success) => {
      // runs in the background - the file's pending payments flag is updated when it ends
      const successMessage = `${pendingPaymentsOperations[operation].label} pending payments initiated`;
      return dispatch(apiBillRunSuccessHandler(success, successMessage));
    })
    .catch(error => {
      dispatch(apiBillRunErrorHandler(error, 'Error'));
      return Promise.reject();
    });
}

export const sendTransactionsReceiveFile = (paymentGateway, fileType, file, paymentsFileType, source) => (dispatch) => {
  const query = sendTransactionsReceiveFileQuery(paymentGateway, fileType, file, paymentsFileType, source);
  const successMessage = 'Transaction response file was successfully uploaded';
  return apiBillRun(query)
    .then(success => dispatch(apiBillRunSuccessHandler(success, successMessage)))
    .catch(error => {
      dispatch(apiBillRunErrorHandler(error, 'Error'));
      return Promise.reject();
    });
}

export const generateReversalsFile = (
  paymentGateway,
  fileType,
  logStamp,
  originalTxids = []
) => (dispatch) => {
  const query = generateReversalsFileQuery(
    paymentGateway,
    fileType,
    logStamp,
    originalTxids
  );

  return apiBillRun(query)
    .then(success => dispatch(
      apiBillRunSuccessHandler(
        success,
        'Reversals file creation initiated'
      )
    ))
    .catch((error) => {
      dispatch(
        apiBillRunErrorHandler(
          error,
          'Error creating reversals file'
        )
      );
      return Promise.reject();
    });
};
