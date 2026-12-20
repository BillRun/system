import React, { Component } from 'react';
import PropTypes from 'prop-types';
import { connect } from 'react-redux';
import withRouter from '@/common/withRouter';
import { List, Map } from 'immutable';
import uuid from 'uuid';
import { titleCase } from 'change-case';
import {
  Button,
  Col,
  Form,
  InputGroup,
  Modal,
  Row,
} from 'react-bootstrap';
import {
  ControlLabel,
  FormGroup,
  Panel,
  InputGroupButton,
} from '@/common/BootstrapCompat';
import EntityList from '@/components/EntityList';
import Field from '@/components/Field';
import { getSettings } from '@/actions/settingsActions';
import { gotEntity } from '@/actions/entityActions';
import { setListPage } from '@/actions/entityListActions';
import {
  setPageTitle,
  showConfirmModal,
} from '@/actions/guiStateActions/pageActions';
import {
  generateReversalsFile,
  setFileType,
  setPaymentGateway,
} from '@/actions/paymentFilesActions';
import {
  paymentReversalsFileTypeOptionsSelector,
  paymentReversalsGatewayOptionsSelector,
  selectedFileTypeSelector,
  selectedPaymentGatewaySelector,
} from '@/selectors/paymentFilesSelectors';
import { getFieldName } from '@/common/Util';
import './Reversals.scss';

class Reversals extends Component {
  static propTypes = {
    paymentGateway: PropTypes.string,
    fileType: PropTypes.string,
    paymentGatewayOptions: PropTypes.array,
    fileTypeOptions: PropTypes.instanceOf(Map),
    router: PropTypes.shape({
      push: PropTypes.func.isRequired,
    }).isRequired,
    dispatch: PropTypes.func.isRequired,
  };

  static defaultProps = {
    paymentGateway: '',
    fileType: '',
    paymentGatewayOptions: [],
    fileTypeOptions: Map(),
  };

  state = {
    refreshString: '',
    showCreateModal: false,
    modalView: 'files',
    selectedFile: Map(),
    candidates: Map(),
    customerIdFilter: '',
    customerIds: [],
  };

  componentDidMount() {
    this.props.dispatch(getSettings('payment_gateways'));
  }

  onChangePaymentGateway = (value) => {
    this.props.dispatch(
      setPaymentGateway(value || '', 'reversals')
    );
  };

  onChangeFileType = (value) => {
    this.props.dispatch(
      setFileType(value || '', 'reversals')
    );
  };

  openCreateModal = () => {
    this.setState({
      showCreateModal: true,
      modalView: 'files',
      selectedFile: Map(),
      candidates: Map(),
      customerIdFilter: '',
      customerIds: [],
    });
  };

  closeCreateModal = () => {
    this.setState({
      showCreateModal: false,
      modalView: 'files',
      selectedFile: Map(),
      candidates: Map(),
      customerIdFilter: '',
      customerIds: [],
    });
  };

  confirmDiscardCandidates = (onConfirm) => {
    if (this.state.candidates.isEmpty()) {
      onConfirm();
      return;
    }

    this.props.dispatch(showConfirmModal({
      message:
        'Leave the screen and empty the reversals candidates list?',
      labelOk: 'Leave',
      labelCancel: 'Stay',
      onOk: onConfirm,
    }));
  };

  requestCloseCreateModal = () => {
    this.confirmDiscardCandidates(this.closeCreateModal);
  };

  openTransactions = (file) => {
    this.props.dispatch(
      setListPage('reversal_candidate_bills', 0)
    );

    this.setState({
      modalView: 'transactions',
      selectedFile: file,
      candidates: Map(),
      customerIdFilter: '',
      customerIds: [],
    });
  };

  backToFiles = () => {
    this.confirmDiscardCandidates(() => this.setState({
      modalView: 'files',
      selectedFile: Map(),
      candidates: Map(),
      customerIdFilter: '',
      customerIds: [],
    }));
  };

  refreshReversals = () => {
    this.setState({
      refreshString: `${Date.now()}`,
    });
  };

  afterCreateReversals = () => {
    this.closeCreateModal();

    setTimeout(this.refreshReversals, 2000);
  };

  createReversals = (file, originalTxids = []) => {
    const { paymentGateway, fileType } = this.props;

    return this.props.dispatch(generateReversalsFile(
      paymentGateway,
      fileType,
      file.get('stamp', ''),
      originalTxids
    ))
      .then(this.afterCreateReversals)
      .catch(() => { });
  };

  confirmReverseAll = (file) => {
    this.props.dispatch(showConfirmModal({
      message:
        'Are you sure you want to reverse all confirmed transactions from this file?',
      labelOk: 'Reverse All',
      labelCancel: 'Cancel',
      onOk: () => this.createReversals(file),
    }));
  };

  isCandidate = (bill) => (
    this.state.candidates.has(`${bill.get('txid', '')}`)
  );

  isReversible = (bill) => (
    bill.get('type', '') === 'rec'
    && !bill.has('cancel')
    && bill.get('waiting_for_confirmation', false) !== true
    && bill.get('cancelled', false) !== true
    && bill.get('rejected', false) !== true
    && bill.get('rejection', false) !== true
    && !bill.has('denied_by')
    && bill.get('is_denial', false) !== true
    && bill.get('assume_approved', false) !== true
    && bill.has('confirmation_time')
  );

  addCandidate = (bill) => {
    const txid = `${bill.get('txid', '')}`;

    this.setState(({ candidates }) => ({
      candidates: candidates.set(txid, bill),
    }));
  };

  unmarkCandidate = (bill) => {
    const txid = `${bill.get('txid', '')}`;

    this.setState(({ candidates }) => ({
      candidates: candidates.delete(txid),
    }));
  };

  removeCandidate = (bill) => {
    const txid = `${bill.get('txid', '')}`;

    this.props.dispatch(showConfirmModal({
      message:
        `Remove transaction ${txid} from the reversals candidates list?`,
      labelOk: 'Remove',
      labelCancel: 'Cancel',
      onOk: () => this.setState(({ candidates }) => ({
        candidates: candidates.delete(txid),
      })),
    }));
  };

  confirmReverseCandidates = () => {
    const { candidates, selectedFile } = this.state;
    const count = candidates.size;

    this.props.dispatch(showConfirmModal({
      message:
        `Do you really want to reverse all ${count} transactions? This action cannot be undone.`,
      labelOk: `Reverse ${count} transactions`,
      labelCancel: 'Cancel',
      onOk: () => this.createReversals(
        selectedFile,
        candidates
          .valueSeq()
          .map(candidate => candidate.get('txid', ''))
          .toArray()
      ),
    }));
  };

  onCustomerIdFilterChange = (event) => {
    this.setState({
      customerIdFilter: event.target.value,
    });
  };

  applyCustomerIdFilter = () => {
    const customerIds = this.state.customerIdFilter
      .split(',')
      .map(value => value.trim())
      .filter(value => /^\d+$/.test(value))
      .map(Number);

    this.setState({ customerIds });
  };

  onCustomerIdFilterKeyDown = (event) => {
    if (event.key === 'Enter') {
      event.preventDefault();
      this.applyCustomerIdFilter();
    }
  };

  isRunning = (item) => (
    item.get('start_process_time', '') !== ''
    && item.get('process_time', '') === ''
  );

  isFinished = (item) => (
    item.get('start_process_time', '') !== ''
    && item.get('process_time', '') !== ''
  );

  isFailed = (item) => {
    const errors = item.get('errors', List());

    return item.get('process_time', '') === ''
      && (
        (List.isList(errors) && !errors.isEmpty())
        || (!List.isList(errors) && errors !== '')
      );
  };

  parseStatus = (item) => {
    if (this.isFailed(item)) {
      return (
        <i
          className="fa fa-exclamation-circle danger-red"
          title="Failed"
        />
      );
    }

    if (this.isRunning(item)) {
      return (
        <i
          className="fa fa-spinner fa-pulse"
          title="Running"
        />
      );
    }

    if (this.isFinished(item)) {
      return (
        <i
          className="fa fa-check-circle success-green"
          title="Finished"
        />
      );
    }

    return '-';
  };

  parseErrors = (item) => {
    const errors = item.get('errors', List());
    const text = List.isList(errors)
      ? errors.join(', ')
      : errors;

    if (typeof text !== 'string' || text.length <= 25) {
      return text;
    }

    return (
      <span title={text}>
        {text.slice(0, 25)}...
      </span>
    );
  };

  parseBoolean = (item, field) => (
    item.get(field.id, false) ? 'Yes' : 'No'
  );

  getLabel = key => (
    getFieldName(key, 'payment_files', titleCase(key))
  );

  getReversalsTableFields = () => [
    {
      id: 'status',
      title: 'Status',
      parser: this.parseStatus,
      cssClass: 'state text-center',
    },
    {
      id: 'stamp',
      title: this.getLabel('stamp'),
    },
    {
      id: 'creation_time',
      title: this.getLabel('creation_time'),
      type: 'datetime',
      cssClass: 'long-date',
    },
    {
      id: 'cpg_name',
      title: this.getLabel('payment_gateway'),
    },
    {
      id: 'cpg_file_type',
      title: this.getLabel('file_type'),
    },
    {
      id: 'start_process_time',
      title: this.getLabel('start_process_time'),
      type: 'mongodatetime',
      cssClass: 'long-date',
    },
    {
      id: 'process_time',
      title: this.getLabel('process_time'),
      type: 'mongodatetime',
      cssClass: 'long-date',
    },
    {
      id: 'file_name',
      title: this.getLabel('file_name'),
    },
    {
      id: 'errors',
      title: this.getLabel('errors'),
      parser: this.parseErrors,
    },
  ];

  getReversalsProjectFields = () => ({
    stamp: 1,
    creation_time: 1,
    cpg_name: 1,
    cpg_file_type: 1,
    start_process_time: 1,
    process_time: 1,
    file_name: 1,
    errors: 1,
  });

  getRequestFilesTableFields = () => [
    {
      id: 'status',
      title: 'Status',
      parser: this.parseStatus,
      cssClass: 'state text-center',
    },
    {
      id: 'stamp',
      title: this.getLabel('stamp'),
    },
    {
      id: 'creation_time',
      title: this.getLabel('creation_time'),
      type: 'datetime',
      cssClass: 'long-date',
    },
    {
      id: 'file_name',
      title: this.getLabel('file_name'),
    },
    {
      id: 'transactions',
      title: this.getLabel('transactions'),
    },
    {
      id: 'total_amount',
      title: this.getLabel('total_amount'),
    },
    {
      id: 'process_time',
      title: this.getLabel('process_time'),
      type: 'mongodatetime',
      cssClass: 'long-date',
    },
    {
      id: 'errors',
      title: this.getLabel('errors'),
      parser: this.parseErrors,
    },
  ];

  getRequestFilesProjectFields = () => ({
    stamp: 1,
    creation_time: 1,
    file_name: 1,
    transactions: 1,
    total_amount: 1,
    start_process_time: 1,
    process_time: 1,
    errors: 1,
  });

  getTransactionsTableFields = () => [
    {
      id: 'txid',
      title: 'ID',
    },
    {
      id: 'aid',
      title: 'Customer ID',
    },
    {
      id: 'amount',
      title: 'Amount',
    },
    {
      id: 'confirmation_time',
      title: 'Confirmation Time',
      type: 'mongodatetime',
      cssClass: 'long-date',
    },
    {
      id: 'waiting_for_confirmation',
      title: 'Waiting For Confirmation',
      parser: this.parseBoolean,
    },
    {
      id: 'cancelled',
      title: 'Cancelled',
      parser: this.parseBoolean,
    },
    {
      id: 'rejected',
      title: 'Rejected',
      parser: this.parseBoolean,
    },
  ];

  getTransactionsProjectFields = () => ({
    txid: 1,
    aid: 1,
    amount: 1,
    type: 1,
    confirmation_time: 1,
    waiting_for_confirmation: 1,
    cancelled: 1,
    rejected: 1,
    rejection: 1,
    denied_by: 1,
    is_denial: 1,
    assume_approved: 1,
    cancel: 1,
    log_stamp: 1,
  });

  getPredefinedReport = (file) => {
    const creationTimeKey = uuid.v4();

    return {
      key: `Reversals file: ${file.get(
        'file_name',
        file.get('stamp', '')
      )}`,
      entity: 'bills',
      type: 0,
      columns: [
        {
          key: creationTimeKey,
          field_name: 'urt',
          label: 'Creation Time',
          op: '',
          entity: 'bills',
        },
        {
          key: uuid.v4(),
          field_name: 'aid',
          label: 'Customer ID',
          op: '',
          entity: 'bills',
        },
        {
          key: uuid.v4(),
          field_name: 'txid',
          label: 'BillRun Transaction ID',
          op: '',
          entity: 'bills',
        },
        {
          key: uuid.v4(),
          field_name: 'amount',
          label: 'Amount',
          op: '',
          entity: 'bills',
        },
        {
          key: uuid.v4(),
          field_name: 'type',
          label: 'Type',
          op: '',
          entity: 'bills',
        },
        {
          key: uuid.v4(),
          field_name: 'log_stamp',
          label: 'Payment Gateway File ID',
          op: '',
          entity: 'bills',
        },
      ],
      conditions: [
        {
          field: 'log_stamp',
          op: 'in',
          value: file.get('stamp', ''),
          type: 'string',
          entity: 'bills',
        },
        {
          field: 'rejection',
          op: 'ne',
          value: true,
          type: 'boolean',
          entity: 'bills',
        },
      ],
      sorts: [
        {
          field: creationTimeKey,
          op: -1,
        },
      ],
      formats: [
        {
          field: creationTimeKey,
          op: 'datetime_format',
          value: 'd/m/Y H:i',
        },
      ],
    };
  };

  goToReport = (file) => {
    this.props.dispatch(
      gotEntity(
        'reports',
        this.getPredefinedReport(file)
      )
    );

    this.props.dispatch(
      setPageTitle('Reversals Report')
    );

    this.props.router.push({
      pathname: 'reports/report',
      query: {
        type: 'predefined',
      },
    });
  };

  renderPanelHeader = () => {
    const canCreate = (
      this.props.paymentGateway !== ''
      && this.props.fileType !== ''
    );

    return (
      <div>
        &nbsp;

        <div className="pull-right">
          <Button
            variant="primary"
            className="btn-xs"
            disabled={!canCreate}
            onClick={this.openCreateModal}
          >
            <i className="fa fa-plus" />
            {' '}
            Create Reversals File
          </Button>
        </div>
      </div>
    );
  };

  renderRequestFiles = () => (
    <EntityList
      entityKey="paymentsTransactionsRequest"
      forceRefetchItems={true}
      api="get"
      showRevisionBy={false}
      baseFilter={{
        source: 'custom_payment_files',
        cpg_name: {
          $in: [this.props.paymentGateway],
        },
        cpg_type: {
          $in: ['transactions_request'],
        },
        is_batch_log: {
          $ne: true,
        },
      }}
      tableFields={this.getRequestFilesTableFields()}
      projectFields={this.getRequestFilesProjectFields()}
      listActions={[
        {
          type: 'refresh',
        },
      ]}
      actions={[
        {
          type: 'reverse-all',
          label: 'Reverse All',
          showIcon: false,
          actionStyle: 'primary',
          actionSize: 'xsmall',
          onClick: this.confirmReverseAll,
        },
        {
          type: 'reverse-specific',
          label: 'Reverse Specific Transactions',
          showIcon: false,
          actionStyle: 'default',
          actionSize: 'xsmall',
          onClick: this.openTransactions,
        },
      ]}
      defaultSort={Map({
        creation_time: -1,
      })}
    />
  );

  renderCustomerIdFilter = () => (
    <FormGroup>
      <ControlLabel>
        Customer IDs
      </ControlLabel>

      <InputGroup>
        <Form.Control
          value={this.state.customerIdFilter}
          placeholder="Comma-delimited integers"
          onChange={this.onCustomerIdFilterChange}
          onKeyDown={this.onCustomerIdFilterKeyDown}
        />

        <InputGroupButton>
          <Button
            variant="outline-secondary"
            onClick={this.applyCustomerIdFilter}
          >
            Filter
          </Button>
        </InputGroupButton>
      </InputGroup>
    </FormGroup>
  );

  renderCandidates = () => {
    const { candidates } = this.state;

    return (
      <Panel header="Reversals Candidates">
        {candidates.isEmpty() && (
          <p>No transactions selected.</p>
        )}

        {!candidates.isEmpty() && (
          <div>
            {candidates.valueSeq().map(candidate => (
              <div
                className="clearfix"
                key={`${candidate.get('txid', '')}`}
              >
                <span>
                  ID: {candidate.get('txid', '')}
                  {' '}
                  (Customer ID: {candidate.get('aid', '')}
                  {' '}
                  Amount: {candidate.get('amount', '')})
                </span>

                <Button
                  variant="link"
                  className="pull-right"
                  title="Remove"
                  onClick={() => (
                    this.removeCandidate(candidate)
                  )}
                >
                  <i className="fa fa-times danger-red" />
                </Button>
              </div>
            )).toArray()}

            <Button
              variant="primary"
              className="btn-sm"
              onClick={this.confirmReverseCandidates}
            >
              Reverse {candidates.size} transactions
            </Button>
          </div>
        )}
      </Panel>
    );
  };

  renderTransactions = () => {
    const { selectedFile, customerIds } = this.state;

    const baseFilter = {
      log_stamp: selectedFile.get('stamp', ''),
    };

    if (customerIds.length > 0) {
      baseFilter.aid = {
        $in: customerIds,
      };
    }

    return (
      <Row>
        <Col lg={9}>
          {this.renderCustomerIdFilter()}

          <EntityList
            entityKey="reversalCandidateBills"
            forceRefetchItems={true}
            showPanelHeader={false}
            itemType="reversal_candidate_bill"
            itemsType="reversal_candidate_bills"
            collection="bills"
            api="get"
            showRevisionBy={false}
            baseFilter={baseFilter}
            tableFields={this.getTransactionsTableFields()}
            projectFields={this.getTransactionsProjectFields()}
            actions={[
              {
                type: 'mark-reversal',
                label: 'Mark as candidate for reversal',
                showIcon: false,
                actionStyle: 'primary',
                actionSize: 'xsmall',
                show: bill => (
                  this.isReversible(bill)
                  && !this.isCandidate(bill)
                ),
                onClick: this.addCandidate,
              },
              {
                type: 'unmark-reversal',
                label: 'Unmark as candidate for reversal',
                showIcon: false,
                actionStyle: 'default',
                actionSize: 'xsmall',
                show: bill => this.isCandidate(bill),
                onClick: this.unmarkCandidate,
              },
            ]}
            defaultSort={Map({
              urt: -1,
            })}
          />
        </Col>

        <Col lg={3}>
          {this.renderCandidates()}
        </Col>
      </Row>
    );
  };

  renderCreateModal = () => {
    const {
      showCreateModal,
      modalView,
      selectedFile,
    } = this.state;

    return (
      <Modal
        show={showCreateModal}
        onHide={this.requestCloseCreateModal}
        size="lg"
        dialogClassName="reversals-modal"
      >
        <div className="modal-header">
          <button
            type="button"
            className="close"
            aria-label="Close"
            onClick={this.requestCloseCreateModal}
          >
            <span aria-hidden="true">&times;</span>
          </button>

          <h4 className="modal-title">
            {modalView === 'transactions' && (
              <Button
                variant="link"
                title="Back"
                onClick={this.backToFiles}
              >
                <i className="fa fa-arrow-left" />
              </Button>
            )}

            {modalView === 'files'
              ? 'Create Reversals File'
              : `Reverse Specific Transactions from ${selectedFile.get(
                'file_name',
                ''
              )}`}
          </h4>
        </div>

        <Modal.Body>
          {modalView === 'files'
            ? this.renderRequestFiles()
            : this.renderTransactions()}
        </Modal.Body>
      </Modal>
    );
  };

  render() {
    const {
      paymentGateway,
      fileType,
      paymentGatewayOptions,
      fileTypeOptions,
    } = this.props;

    const showTable = (
      paymentGateway !== ''
      && fileType !== ''
    );

    return (
      <div>
        {this.renderCreateModal()}

        <Panel header={this.renderPanelHeader()}>
          <Col lg={12}>
            <Form className="form-horizontal">
              <FormGroup>
                <Col as={ControlLabel} sm={3}>
                  {this.getLabel('payment_gateway')}
                </Col>

                <Col sm={5} lg={4}>
                  <Field
                    fieldType="select"
                    value={paymentGateway}
                    options={paymentGatewayOptions}
                    onChange={this.onChangePaymentGateway}
                  />
                </Col>
              </FormGroup>

              <FormGroup>
                <Col as={ControlLabel} sm={3}>
                  {this.getLabel('file_type')}
                </Col>

                <Col sm={5} lg={4}>
                  <Field
                    fieldType="select"
                    value={fileType}
                    options={fileTypeOptions.get(
                      paymentGateway,
                      []
                    )}
                    onChange={this.onChangeFileType}
                    disabled={paymentGateway === ''}
                  />
                </Col>
              </FormGroup>
            </Form>
          </Col>

          {showTable && (
            <Col lg={12}>
              <EntityList
                entityKey="paymentsReversals"
                forceRefetchItems={true}
                api="get"
                showRevisionBy={false}
                baseFilter={{
                  source: 'custom_payment_files',
                  cpg_name: {
                    $in: [paymentGateway],
                  },
                  cpg_type: {
                    $in: ['reversals'],
                  },
                  cpg_file_type: {
                    $in: [fileType],
                  },
                }}
                tableFields={
                  this.getReversalsTableFields()
                }
                projectFields={
                  this.getReversalsProjectFields()
                }
                listActions={[
                  {
                    type: 'refresh',
                  },
                ]}
                actions={[
                  {
                    type: 'report',
                    helpText: 'Report',
                    show: this.isFinished,
                    onClick: this.goToReport,
                  },
                ]}
                defaultSort={Map({
                  creation_time: -1,
                })}
                refreshString={
                  this.state.refreshString
                }
              />
            </Col>
          )}
        </Panel>
      </div>
    );
  }
}

const mapStateToProps = (state, props) => ({
  paymentGatewayOptions:
    paymentReversalsGatewayOptionsSelector(
      state,
      props
    ),
  fileTypeOptions:
    paymentReversalsFileTypeOptionsSelector(
      state,
      props
    ),
  paymentGateway:
    selectedPaymentGatewaySelector(
      state,
      props,
      'reversals'
    ),
  fileType:
    selectedFileTypeSelector(
      state,
      props,
      'reversals'
    ),
});

export default withRouter(
  connect(mapStateToProps)(Reversals)
);
