import React, { Component } from "react";
import PropTypes from "prop-types";
import { connect } from "react-redux";
import withRouter from '@/common/withRouter';
import { List, Map, fromJS } from "immutable";
import moment from "moment";
import uuid from 'uuid';
import pluralize from "pluralize";
import { titleCase } from "change-case";
import { Form, Col, Button, Modal } from "react-bootstrap";
import { ControlLabel, FormGroup, Panel } from "@/common/BootstrapCompat";
import { WithTooltip } from "@/components/Elements";
import EntityList from "@/components/EntityList";
import Field from "@/components/Field";
import GeneratePaymentFileForm from "./GeneratePaymentFileForm";
import PaymentFileDetails from "./PaymentFileDetails";
import {
  paymentRequestFilesSelector,
  paymentRequestGatewayOptionsSelector,
  paymentRequestFileTypeOptionsOptionsSelector,
  isRunningRequestPaymentFilesSelector,
  selectedPaymentGatewaySelector,
  selectedFileTypeSelector,
} from "@/selectors/paymentFilesSelectors";
import { getSettings } from "@/actions/settingsActions";
import { showFormModal, showConfirmModal } from "@/actions/guiStateActions/pageActions";
import {
  getRunningRequestPaymentFiles,
  cleanRunningRequestPaymentFiles,
  cleanRequestPaymentFilesTable,
  sendGenerateNewFile,
  validateGeneratePaymentFile,
  setPaymentGateway,
  setFileType,
  cancelTransactionsRequestFile,
  sendHandlePendingPayments,
  getBatchPaymentFiles,
} from "@/actions/paymentFilesActions";
import { gotEntity } from '@/actions/entityActions';
import { setPageTitle } from '@/actions/guiStateActions/pageActions';
import { getFieldName } from "@/common/Util";
import { reportBillsFieldsSelector} from '@/selectors/reportSelectors';

class RequestPaymentFiles extends Component {

  static propTypes = {
    paymentFiles: PropTypes.instanceOf(List),
    reportBillsFields: PropTypes.instanceOf(List),
    paymentGateway: PropTypes.string,
    fileType: PropTypes.string,
    paymentGatewayOptions: PropTypes.array,
    fileTypeOptionsOptions: PropTypes.instanceOf(Map),
    isRunningPaymentFiles: PropTypes.number,
    router: PropTypes.shape({
      push: PropTypes.func.isRequired,
    }).isRequired,
    dispatch: PropTypes.func.isRequired,
  };

  static defaultProps = {
    paymentGateway: '',
    fileType: '',
    paymentFiles: List(),
    reportBillsFields: List(),
    paymentGatewayOptions: [],
    fileTypeOptionsOptions: Map(),
    isRunningPaymentFiles: 0,
  };

  static secReloadDelayAfterGenerateFile = 2;
  static maxAutoReloadData = 30;
  static secAutoReloadData = [1, 2, 4, 8, 16, 32, 60]; // last delay will repeat until reached the the limit (maxAutoReloadData)

  state = {
    refreshString: '',
    autoReloadCount: 0,
    showCancelWarning: false,
    cancelTarget: null,
    expandedBatches: Map(),
  };

  componentDidMount() {
    const { paymentGateway, fileType } = this.props;
    this.props.dispatch(getSettings("payment_gateways"));
    if (paymentGateway !== '' && fileType !== '') {
      this.props.dispatch(getRunningRequestPaymentFiles(paymentGateway, fileType));
    }
  }

  componentDidUpdate(prevProps, prevState) {
    // eslint-disable-line no-unused-vars
    const { paymentGateway, fileType, isRunningPaymentFiles } = this.props;
    const { autoReloadCount } = this.state;
    const isRunningPaymentFilesChanged = isRunningPaymentFiles !== prevProps.isRunningPaymentFiles;
    const isRequiredSelected = paymentGateway !== "" && fileType !== "";
    const isRequiredChanged = `${paymentGateway}_${fileType}` !== `${prevProps.paymentGateway}_${prevProps.fileType}`;
    const isAutoReloadCountChanged = autoReloadCount !== prevProps.autoReloadCount;
    if (isRequiredChanged) {
      this.props.dispatch(cleanRunningRequestPaymentFiles());
      this.props.dispatch(cleanRequestPaymentFilesTable());
      this.collapseAllBatches();
    }
    // if Payment Gateway or File Type was changed, stop auto reload
    if (isRequiredChanged && this.reloadTableTimeout) {
      this.autoReloadResetCounter();
    }
    // if Payment Gateway or File Type was set to new values, reload screen data
    if (isRequiredSelected && isRequiredChanged) {
      this.reloadData();
    }
    // new running file added - start auto reload
    if (isRequiredSelected && isRunningPaymentFiles > 0 && prevProps.isRunningPaymentFiles === 0) {
      const resetAutoReloadCount = 1;
      this.setState(() => ({ autoReloadCount: resetAutoReloadCount }));
    }
    // All running file finished - stop auto reload
    if (isRunningPaymentFilesChanged && isRunningPaymentFiles === 0) {
      this.autoReloadResetCounter();
    }
    // Auto Reload counter changed, set next auto rerun if not reseted and less then Max reloads
    if (isAutoReloadCountChanged) {
      clearTimeout(this.reloadTableTimeout);
      const isAutoReloadCountLessThenMax = autoReloadCount < RequestPaymentFiles.maxAutoReloadData;
      if (isRequiredSelected && isAutoReloadCountLessThenMax && autoReloadCount > 0) {
        const delay = this.getAutoReloadNextDelay();
        this.reloadTableTimeout = setTimeout(this.autoReloadData, delay, autoReloadCount);
      }
    }
  }

  componentWillUnmount() {
    this.props.dispatch(cleanRunningRequestPaymentFiles());
    if (this.reloadTableTimeout) {
      clearTimeout(this.reloadTableTimeout);
    }
    this.props.dispatch(setPageTitle(''));
  }

  // class variable for auto reload timer
  reloadTableTimeout = null;

  autoReloadResetCounter = () => {
    this.setState(() => ({ autoReloadCount: 0 }));
  };

  autoReloadData = (currCount) => {
    this.reloadData();
    this.setState(() => ({ autoReloadCount: currCount + 1 }));
  };

  getAutoReloadNextDelay = () => {
    const { autoReloadCount } = this.state;
    const index = autoReloadCount - 1;
    const sec = index < RequestPaymentFiles.secAutoReloadData.length
      ? RequestPaymentFiles.secAutoReloadData[index]
      : RequestPaymentFiles.secAutoReloadData[RequestPaymentFiles.secAutoReloadData.length - 1];
    return sec * 1000;
  };

  fetchRunningPaymentFiles = (paymentGateway, fileType) => {
    this.props.dispatch(getRunningRequestPaymentFiles(paymentGateway, fileType));
  };

  onChangePaymentGatewayValue = (value) => {
    const paymentGateway = value && value.length ? value : "";
    this.props.dispatch(setPaymentGateway(paymentGateway, 'request'));
  };

  onChangeFileTypeValue = (value) => {
    const fileType = value && value.length ? value : "";
    this.props.dispatch(setFileType(fileType, 'request'));
  };

  onShowDetails = (data) => {
    const isBatch = this.isBatchRow(data);
    const config = {
      title: isBatch
        ? `Details of ${this.getLabel("batch_id").toLowerCase()} ${data.get("stamp", "")}`
        : `Details of ${this.getLabel("stamp").toLowerCase()} ${data.get("stamp", "")}`,
      labelCancel: "Hide",
      showOnOk: false,
      skipConfirmOnClose: true,
    };
    const fields = fromJS(isBatch ? this.getBatchDetailsFields() : this.getDetailsFields()).map(this.fixDetailsFields);
    const values = data.map(this.fixDetailsValues);
    const item = Map({ values, fields: fields });
    return this.props.dispatch(showFormModal(item, PaymentFileDetails, config));
  };

  isBatchRow = (item) => item.get('is_batch_log', false) === true;

  isBatchExpanded = (item) => this.state.expandedBatches.has(item.get('stamp', ''));

  onExpandBatch = (item) => {
    const batchId = item.get('stamp', '');
    this.props.dispatch(getBatchPaymentFiles(batchId, this.getProjectFields()))
      .then((files) => {
        this.setState((prevState) => ({ expandedBatches: prevState.expandedBatches.set(batchId, files) }));
      })
      .catch(() => {});
  };

  onCollapseBatch = (item) => {
    const batchId = item.get('stamp', '');
    this.setState((prevState) => ({ expandedBatches: prevState.expandedBatches.delete(batchId) }));
  };

  collapseAllBatches = () => {
    this.setState(() => ({ expandedBatches: Map() }));
  };

  // a data reload must not collapse open batches - their nested file rows are
  // re-fetched instead (e.g. a just-cancelled file's status)
  refreshExpandedBatches = () => {
    this.state.expandedBatches.keySeq().forEach((batchId) => {
      this.props.dispatch(getBatchPaymentFiles(batchId, this.getProjectFields()))
        .then((files) => {
          this.setState((prevState) => (
            prevState.expandedBatches.has(batchId)
              ? { expandedBatches: prevState.expandedBatches.set(batchId, files) }
              : null
          ));
        })
        .catch(() => {});
    });
  };

  onListRefresh = () => {
    const { paymentGateway, fileType } = this.props;
    this.fetchRunningPaymentFiles(paymentGateway, fileType);
    this.refreshExpandedBatches();
  };

  getListActions = () => [{ type: "refresh" }];

  getRowActions = () => {
    return [
      { type: "expand", onClick: this.onExpandBatch, helpText: "Show the batch files", show: (item) => this.isBatchRow(item) && !this.isBatchExpanded(item) },
      { type: "collapse", onClick: this.onCollapseBatch, helpText: "Hide the batch files", show: (item) => this.isBatchRow(item) && this.isBatchExpanded(item) },
      { type: "view", onClick: this.onShowDetails, helpText: "Details", onClickColumn: "stamp" },
      { type: "report", onClick: this.goToReport, helpText: this.getHelpTextForReport, show: this.isFinished, enable: this.getAffectsBills},
      { type: "cancel", onClick: this.onClickCancelFile, helpText: "Cancel File", show: this.isCancellable, enable: this.isCancellable },
      { type: "approve", onClick: this.onAskApprovePendingPayments, helpText: "Approve pending payments", show: this.hasPendingPayments },
      { type: "reject", onClick: this.onAskRejectPendingPayments, helpText: "Reject pending payments", show: this.hasPendingPayments },
    ];
  }

  hasPendingPayments = (item) => this.isFinished(item)
    && this.getAffectsBills(item)
    && item.get("cancellation_status", "") === ""
    && item.get("file_status", "") !== "assume_approved"
    && item.get("waiting_for_confirmation", false) === true;

  onAskApprovePendingPayments = (data) => this.onAskHandlePendingPayments(data, 'approve');

  onAskRejectPendingPayments = (data) => this.onAskHandlePendingPayments(data, 'reject');

  onAskHandlePendingPayments = (data, operation) => {
    const linkedResponseFiles = data.get("linked_approval_files", 0) + data.get("linked_rejection_files", 0);
    if (linkedResponseFiles > 0) {
      this.confirmHandlePendingPayments(data, operation);
      return;
    }
    const warning = {
      message: "There are no rejection / approval files associated with the current file! Continue?",
      labelOk: "Continue",
      type: "delete",
      // the confirm modal is closed right after onOk, open the next one after it
      onOk: () => setTimeout(() => this.confirmHandlePendingPayments(data, operation), 0),
    };
    this.props.dispatch(showConfirmModal(warning));
  };

  confirmHandlePendingPayments = (data, operation) => {
    const action = operation === 'approve' ? 'Approve' : 'Reject';
    const confirm = {
      message: `${action} all pending payments associated with this file? This action is irreversible.`,
      labelOk: action,
      type: "delete",
      onOk: () => this.onHandlePendingPaymentsOk(data, operation),
    };
    this.props.dispatch(showConfirmModal(confirm));
  };

  onHandlePendingPaymentsOk = (data, operation) => this.props
    .dispatch(sendHandlePendingPayments(data.get("stamp", ""), operation))
    .then(this.reloadData)
    .catch(this.reloadData);

  getFilterFields = () => [{ id: "creation_time", placeholder: this.getLabel("creation_time") }];

  getLabel = (key) => getFieldName(key, "payment_files", titleCase(key));

  getPredefinedReportConfiguration = (line) => {
    const { reportBillsFields, paymentGateway } = this.props;
    const keyCreationTime = uuid.v4();
    const entity = "bills";
    const isBatch = this.isBatchRow(line);
    // a batch level row reports all the bills of the batch (by batch_id),
    // a file level row reports the bills of that file only (by log_stamp)
    const reportCondition = isBatch
      ? { field: "batch_id", op: "in", value: line.get('stamp', ''), type: "string", entity: entity }
      : { field: "log_stamp", op: "in", value: line.get('stamp', ''), type: "string", entity: entity };
    let report = {
      key: isBatch ? `Batch ID: ${line.get('stamp', '')}` : `File name: ${line.get('file_name', '')}`,
      entity: entity,
      type: 0,
      columns: [
        { key: keyCreationTime, field_name: "urt", label: "Creation Time", op: "", entity: entity},
        { key: uuid.v4(), field_name: "aid", label: "Customer ID", op: "", entity: entity},
        { key: uuid.v4(), field_name: "txid", label: "BillRun Transaction ID", op: "", entity: entity},
        { key: uuid.v4(), field_name: "amount", label: "Original Absolute Due Amount", op: "", entity: entity},
        { key: uuid.v4(), field_name: "rejected", label: "Rejected Payment?", op: "", entity: entity},
        { key: uuid.v4(), field_name: "waiting_for_confirmation", label: "Waiting For Confirmation?", op: "", entity: entity},
        { key: uuid.v4(), field_name: "type", label: "Type", op: "", entity: entity},
        { key: uuid.v4(), field_name: "log_stamp", label: "Payment Gateway File ID", op: "", entity: entity},
        { key: uuid.v4(), field_name: "due", label: "Due Amount (Sum)", op: "", entity: entity},
      ],
      conditions: [
        reportCondition,
        { field: "rejection", op: "ne", value: true, type: "boolean", entity: "bills" },
      ],
      sorts: [
        { "field": keyCreationTime, "op": -1 },
      ],
      formats: [
        { field: keyCreationTime, op: "datetime_format", value: "d/m/Y H:i" },
      ],
    };

    //add addition field to columns array
    reportBillsFields.forEach((reportBillsFiled) => {
      if(!reportBillsFiled.get('payment_gateway', false) || reportBillsFiled.get('payment_gateway') === paymentGateway){
        let column = {
          'key': uuid.v4(),
          'field_name': reportBillsFiled.get('field_name', ''),
          'label': reportBillsFiled.get('title', ''),
          'entity': entity
        };
        report.columns.push(column);
      }
    });
    return report;
  }

  goToReport = (data) => {
    this.props.dispatch(gotEntity('reports', this.getPredefinedReportConfiguration(data)));
    this.props.dispatch(setPageTitle('Transactions Request File Report'));
    this.props.router.push({
      pathname: 'reports/report',
      query: {
        type: 'predefined',
      }
    });
  };

  isRunning = (item) => item.get("start_process_time", "") !== "" && item.get("process_time", "") === "";

  isFinished = (item) => item.get("start_process_time", "") !== "" && item.get("process_time", "") !== "";

  isFailed = (item) => item.get("start_process_time", "") === "" && item.get("process_time", "") === "" && item.get("errors", "") !== "";

  parserStatus = (item) => {
    if (this.isCancellationInProgress(item)) {
      return <i className='fa fa-ban' style={{ color: 'orange' }} title="Cancellation in progress" />;
    }
    if (this.isCancellationFailed(item)) {
      return <i className='fa fa-exclamation-triangle' style={{ color: 'orange' }} title="Cancellation failed - click cancel to retry" />;
    }
    if (this.isCancelled(item)) {
      return <i className='fa fa-times-circle danger-red' title="Cancelled" />;
    }
    if (this.isRunning(item)) {
      return <i className='fa fa-spinner fa-pulse' title={this.getLabel("status_running_files")} />;
    }
    if (this.isFinished(item)) {
      return <i className='fa fa-check-circle success-green' title={this.getLabel("status_finished_files")} />;
    }
    if (this.isFailed(item)) {
      return <i className='fa fa-exclamation-circle danger-red' title={this.getLabel("status_failed_files")} />;
    }
    return "-";
  };

  parserError = (item) => {
    const errors = item.get('errors', List());
    if (!errors.isEmpty()) {
      const data = errors.join(', ');
      const maxLen = 25;

      if (typeof data === 'string' && maxLen < data.length) {
        return <span title={data}>{data.slice(0, maxLen)}...</span>;
      }
    }
    return null;
  };

  getDetailsFields = () => [
    { field_name: 'stamp' },
    { field_name: 'batch_id' },
    { field_name: 'creation_time', type: 'datetime' },
    { field_name: 'parameters_string', multiple: true },
    { field_name: 'entities_loaded' },
    { field_name: 'entities_treated' },
    { field_name: 'transactions' },
    { field_name: 'total_amount' },
    { field_name: 'start_process_time', type: 'datetime' },
    { field_name: 'process_time', type: 'datetime' },
    { field_name: 'file_name' },
    { field_name: 'created_by' },
    { field_name: 'errors', multiple: true, lineBreaks: true},
    { field_name: 'warnings', multiple: true },
    { field_name: 'info', multiple: true },
    { field_name: 'affects_bills' },
    { field_name: 'linked_approval_files' },
    { field_name: 'linked_rejection_files' },
    { field_name: 'waiting_for_confirmation', type: 'boolean' },
  ];

  getBatchDetailsFields = () => [
    { field_name: 'stamp', title: this.getLabel('batch_id') },
    { field_name: 'creation_time', type: 'datetime' },
    { field_name: 'parameters_string', multiple: true },
    { field_name: 'files_count' },
    { field_name: 'entities_loaded' },
    { field_name: 'entities_treated' },
    { field_name: 'transactions' },
    { field_name: 'total_amount' },
    { field_name: 'start_process_time', type: 'datetime' },
    { field_name: 'process_time', type: 'datetime' },
    { field_name: 'created_by' },
    { field_name: 'errors', multiple: true, lineBreaks: true},
    { field_name: 'warnings', multiple: true },
    { field_name: 'info', multiple: true },
    { field_name: 'affects_bills' },
  ];

  parserFileName = (item) => (this.isBatchRow(item)
    ? `${item.get('files_count', 0)} files`
    : item.get('file_name', ''));

  getTableFields = () => [
    { id: "status", title: this.getLabel("status"), parser: this.parserStatus, cssClass: "state text-center" },
    { id: "stamp", title: this.getLabel("stamp") },
    { id: "creation_time", title: this.getLabel("creation_time"), type: "datetime", cssClass: "long-date" },
    { id: "parameters_string", title: this.getLabel("parameters_string") },
    { id: "transactions", title: this.getLabel("transactions") },
    { id: "start_process_time", title: this.getLabel("start_process_time"), type: "mongodatetime", cssClass: "long-date" },
    { id: "process_time", title: this.getLabel("process_time"), type: "mongodatetime", cssClass: "long-date" },
    { id: "file_name", title: this.getLabel("file_name"), parser: this.parserFileName },
    { id: "created_by", title: this.getLabel("created_by") },
    { id: "errors", title: this.getLabel("errors"), parser: this.parserError },
  ];

  getProjectFields = () => ({
    creation_time: 1,
    parameters_string: 1,
    transactions: 1,
    start_process_time: 1,
    process_time: 1,
    file_name: 1,
    stamp: 1,
    created_by: 1,
    errors: 1,
    warnings: 1,
    info: 1,
    affects_bills: 1,
    cancellation_status: 1,
    file_status: 1,
    linked_approval_files: 1,
    linked_rejection_files: 1,
    waiting_for_confirmation: 1,
    is_batch_log: 1,
    batch_id: 1,
    files_count: 1,
    total_amount: 1,
    entities_loaded: 1,
    entities_treated: 1,
  });

  getDefaultSort = () => Map({ creation_time: -1 });

  getGeneratePaymentFileTooltipText = () => {
    const { isRunningPaymentFiles, paymentGateway, fileType } = this.props;
    if (paymentGateway === "") {
      return `Please select ${this.getLabel("payment_gateway")}`;
    }
    if (fileType === "") {
      return `Please select ${this.getLabel("file_type")}`;
    }
    if (isRunningPaymentFiles > 0) {
      return `${isRunningPaymentFiles} files is running...`;
    }
    return "Generate Transactions Request File";
  };

  fixDetailsFields = (field) => this.fixGeneratePaymentFileFields(field);

  fixDetailsValues = (value) => Map.isMap(value) && value.has('sec') ? moment.unix(value.get('sec')) : value;

  fixGeneratePaymentFileFields = (field) =>
    field.withMutations((fieldWithMutations) => {
      if (!field.has("field_name")) {
        fieldWithMutations.set("field_name", field.get("name", ""));
      }
      if (!field.has("editable")) {
        fieldWithMutations.set("editable", true);
      }
      if (!field.has("display")) {
        fieldWithMutations.set("display", true);
      }
      if (!field.has("title")) {
        const label = this.getLabel(fieldWithMutations.get("field_name", ""));
        fieldWithMutations.set("title", titleCase(label));
      }
    });

  onClickGenerateNewFile = () => {
    const fields = this.getGenerateNewFileFields();
    const config = {
      title: "Generate Transactions Request File",
      labelOk: "Generate",
      onOk: this.onGenerateNewFileClickOK,
    };
    const item = Map({ fields, values: Map() });
    return this.props.dispatch(showFormModal(item, GeneratePaymentFileForm, config));
  };

  getGenerateNewFileFields = () => {
    const { paymentFiles, isRunningPaymentFiles, paymentGateway, fileType } = this.props;
    const isRequiredFieldsSelected = paymentGateway !== "" && fileType !== "";
    const showGeneratePaymentFile = isRunningPaymentFiles === 0 && isRequiredFieldsSelected;
    if (!showGeneratePaymentFile) {
      return List();
    }

    const additionalFields = List([
      Map({ name: 'aids', title: 'Include Customer IDs', type: 'text' }),
      Map({ name: 'invoices', title: 'Include Invoices IDs', type: 'text' }),
      Map({ name: 'exclude_accounts', title: 'Exclude Customer IDs', type: 'text' }),
      Map({ name: 'billrun_key', title: 'Invoice BillRun Key', type: 'text' }),
      Map({ name: 'min_invoice_date', title: 'Minimum Invoice Date', type: 'date' }),
      Map({
        name: 'mode',
        title: 'Charge/Refund',
        type: 'select',
        select_list: true,
        select_options: List([
          Map({ label: '', value: '' }),
          Map({ label: 'Charges only', value: 'charge' }),
          Map({ label: 'Refunds only', value: 'refund' })
        ]),
      }),
      Map({ name: 'pay_mode', title: 'Payment per invoice?', type: 'boolean' }),
    ]);

    const fields = paymentFiles
      .find((paymentFile) => paymentFile.get("name", "") === paymentGateway, null, Map())
      .get("transactions_request", List())
      .find((transactionsRequest) => transactionsRequest.get("file_type", "") === fileType, null, Map())
      .get("parameters", List())

      return additionalFields.concat(fields).map(this.fixGeneratePaymentFileFields);
  };

  getAffectsBills = (data) => {
    return data.get("affects_bills", true);
  }

  normalizeAids = (data) => {
    const aids = data.get('aids', '');

    if (typeof aids !== 'string' || aids.trim() === '') {
      return data;
    }

    const aidList = aids
      .split(',')
      .map(aid => aid.trim())
      .filter(aid => aid !== '')
      .map(aid => Number(aid));

    return aidList.every(aid => Number.isFinite(aid))
      ? data.set('aids', aidList)
      : data;
  }

  getHelpTextForReport = (data) => {
    return data.get("affects_bills", true) ? "Report" : "This file does not generate any reportable bills entities. Please refer to the generated file for details.";
  }

  isCancellationInProgress = (item) => item.get('cancellation_status', '') === 'cancellation_in_progress';

  isCancellationFailed = (item) => item.get('cancellation_status', '') === 'cancellation_failed';

  isCancelled = (item) => item.get('cancellation_status', '') === 'cancelled';

  // cancellation stays a per-file operation - not available on batch level rows
  isCancellable = (item) =>
    !this.isBatchRow(item) &&
    item.get('affects_bills', true) === true &&
    item.get('process_time', '') !== '' &&
    !this.isCancellationInProgress(item) &&
    !this.isCancelled(item) &&
    // no payments left waiting for confirmation (all approved / rejected) - nothing to cancel.
    // Files generated before the flag existed don't have it, so only an explicit false hides the action
    item.get('waiting_for_confirmation', true) !== false;

  onClickCancelFile = (item) => {
    this.setState({ showCancelWarning: true, cancelTarget: item });
  };

  onConfirmCancelFile = () => {
    const { cancelTarget } = this.state;
    const { paymentGateway } = this.props;
    this.setState({ showCancelWarning: false, cancelTarget: null });
    this.props.dispatch(
      cancelTransactionsRequestFile(cancelTarget.get('stamp'), paymentGateway)
    ).then(this.reloadData).catch(() => {});
  };

  onDismissCancelWarning = () => {
    this.setState({ showCancelWarning: false, cancelTarget: null });
  };

  onGenerateNewFileClickOK = (paymentFile) => {
    const { paymentGateway, fileType } = this.props;
    if (!this.props.dispatch(validateGeneratePaymentFile(paymentFile))) {
      return false;
    }
    let data = paymentFile.get("values", Map());
    if (data.get('mode') === '') {
      data = data.delete('mode');
    }
    if (data.has('pay_mode')) {
      const payModeValue = data.get('pay_mode') ? 'multiple_payments' : 'one_payment';
      data = data.set('pay_mode', payModeValue);
    }

    data = this.normalizeAids(data);

    if (data.has('min_invoice_date')) {
      const minInvoiceDate = data.get('min_invoice_date');

      data = data.set(
          'min_invoice_date',
          minInvoiceDate && moment(minInvoiceDate).isValid()
              ? moment(minInvoiceDate).format('YYYY-MM-DD')
              : undefined
      );
    }
    if (data.has('collection_date')) {
      data = data.set('collection_date', moment(data.get('collection_date')).format('YYYY-MM-DD'));
    }
    return this.props
      .dispatch(sendGenerateNewFile(paymentGateway, fileType, data))
      .then(this.afterSuccessGenerateNewFile)
      .catch(() => Promise.reject());
  };

  afterSuccessGenerateNewFile = () => {
    const reloadAfter = RequestPaymentFiles.secReloadDelayAfterGenerateFile * 1000;
    setTimeout(this.reloadData, reloadAfter);
    return Promise.resolve();
  };

  reloadData = () => {
    const { paymentGateway, fileType } = this.props;
    this.setState(() => ({ refreshString: moment().format() }));
    this.fetchRunningPaymentFiles(paymentGateway, fileType);
    this.refreshExpandedBatches();
  };

  renderPanelHeader = () => {
    const { isRunningPaymentFiles, paymentGateway, fileType } = this.props;
    const isRequiredFieldsSelected = paymentGateway !== "" && fileType !== "";
    const showGeneratePaymentFile = isRunningPaymentFiles === 0 && isRequiredFieldsSelected;
    const label = isRequiredFieldsSelected ? `${isRunningPaymentFiles} running ${pluralize("file", isRunningPaymentFiles)}` : "\u00A0";
    return (
      <div>
        {label}
        <div className='pull-right'>
          {
            <WithTooltip helpText={this.getGeneratePaymentFileTooltipText()}>
              <Button
                onClick={this.onClickGenerateNewFile}
                variant="primary"
                className="btn-xs"
                disabled={!showGeneratePaymentFile}
              >
                <i className="fa fa-plus" /> Generate Transactions Request File
              </Button>
            </WithTooltip>
          }
        </div>
      </div>
    );
  };

  render() {
    const { paymentGateway, fileType, paymentGatewayOptions, fileTypeOptionsOptions } = this.props;
    const { refreshString, showCancelWarning, expandedBatches } = this.state;
    const fileTypeOptions = fileTypeOptionsOptions.get(paymentGateway, []);
    const disabledFileType = paymentGateway === '';
    const showTable = paymentGateway !== '' && fileType !== '';

    return (
      <div>
      <Modal show={showCancelWarning} onHide={this.onDismissCancelWarning}>
        <Modal.Header closeButton>
          <Modal.Title>Cancel Transactions Request File</Modal.Title>
        </Modal.Header>
        <Modal.Body>
          <p><strong>Warning:</strong> Only cancel a file which was not already accepted by the payment service provider.</p>
        </Modal.Body>
        <Modal.Footer>
          <Button bsStyle="danger" onClick={this.onConfirmCancelFile}>Cancel File</Button>
          <Button onClick={this.onDismissCancelWarning}>Dismiss</Button>
        </Modal.Footer>
      </Modal>
      <Panel header={this.renderPanelHeader()}>
        <Col lg={12}>
          <Form className="form-horizontal">
            <FormGroup>
              <Col as={ControlLabel} sm={3}>
                {this.getLabel('payment_gateway')}
              </Col>
              <Col sm={5} lg={4}>
                <Field fieldType="select" value={paymentGateway} options={paymentGatewayOptions} onChange={this.onChangePaymentGatewayValue} />
              </Col>
            </FormGroup>
            <FormGroup>
              <Col as={ControlLabel} sm={3}>
                {this.getLabel('file_type')}
              </Col>
              <Col sm={5} lg={4}>
                <Field fieldType="select" value={fileType} options={fileTypeOptions} onChange={this.onChangeFileTypeValue} disabled={disabledFileType} />
              </Col>
            </FormGroup>
          </Form>
        </Col>
        {showTable && (
          <Col lg={12}>
            <EntityList
              fetchOnMount={false}
              entityKey="paymentsTransactionsRequest"
              api="get"
              showRevisionBy={false}
              baseFilter={{
                source: 'custom_payment_files',
                cpg_name: paymentGateway,
                cpg_file_type: fileType,
                // only split files carry batch_id - they show nested under their
                // batch row (the batch log itself has no batch_id, only is_batch_log)
                batch_id: { $exists: false },
              }}
              // filterFields={this.getFilterFields()}
              tableFields={this.getTableFields()}
              projectFields={this.getProjectFields()}
              listActions={this.getListActions()}
              actions={this.getRowActions()}
              defaultSort={this.getDefaultSort()}
              refreshString={refreshString}
              onListRefresh={this.onListRefresh}
              subItems={expandedBatches}
              subItemsKeyField="stamp"
            />
          </Col>
        )}
      </Panel>
      </div>
    );
  }
}

const mapStateToProps = (state, props) => ({
  paymentFiles: paymentRequestFilesSelector(state, props) || undefined,
  paymentGatewayOptions: paymentRequestGatewayOptionsSelector(state, props) || undefined,
  fileTypeOptionsOptions: paymentRequestFileTypeOptionsOptionsSelector(state, props) || undefined,
  isRunningPaymentFiles: isRunningRequestPaymentFilesSelector(state, props) || undefined,
  reportBillsFields: reportBillsFieldsSelector(state, props) || undefined,
  paymentGateway: selectedPaymentGatewaySelector(state, props, 'request'),
  fileType: selectedFileTypeSelector(state, props, 'request'),
});

export default withRouter(connect(mapStateToProps)(RequestPaymentFiles));
