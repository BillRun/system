import React, { Component } from 'react';
import PropTypes from 'prop-types';
import { connect } from 'react-redux';
import { Col, Row, Form } from 'react-bootstrap';
import { ControlLabel, FormGroup, Label, Panel } from '@/common/BootstrapCompat';
import { Map, List } from 'immutable';
import moment from 'moment';
import isNumber from 'is-number';
import { Actions } from '@/components/Elements';
import Field from '@/components/Field';
import CycleData from './CycleData';
import CyclesSelector from './CyclesSelector';
import { getCycleName } from './CycleUtil';
import PartialForm from './PartialForm';
import { getCycleQuery, getChargeStatusQuery, getOperationsQuery } from '@/common/ApiQueries';
import { getList, clearList } from '@/actions/listActions';
import { isWorkersSelector } from '@/selectors/appSelectors';
import {
  runBillingCycle,
  runResetCycle,
  chargeAllCycle,
  runBillingCycleWithWorkers,
  getCyclesSchedule,
  cancelCycleSchedule,
} from '@/actions/cycleActions';
import {
  showFormModal,
  showConfirmModal,
  setFormModalError,
} from "@/actions/guiStateActions/pageActions";
import { clearItems } from '@/actions/entityListActions';
import { chargingDaySelector } from '@/selectors/settingsSelector';


class RunCycle extends Component {

  static propTypes = {
    dispatch: PropTypes.func.isRequired,
    cycleAdditionalData: PropTypes.instanceOf(Map),
    chargeStatus: PropTypes.oneOfType([
      PropTypes.instanceOf(Map),
      PropTypes.instanceOf(List),
    ]),
    chargeStatusRefreshed: PropTypes.oneOfType([
      PropTypes.instanceOf(Map),
      PropTypes.instanceOf(List),
    ]),
  };

  static defaultProps = {
    cycleAdditionalData: Map(),
    chargeStatus: Map(),
    chargeStatusRefreshed: Map(),
  };

  static refreshSteps = [
    { timeout: 10000, iterations: 6 },
    { timeout: 60000, iterations: 60 },
  ];

  constructor(props) {
    super(props);
    this.timerAutoRefresh = null;
    this.timerAutoRefreshChargingStatus = null;
    this.timerRefreshAfterRun = null;
  }

  state = {
    selectedCycle: Map(),
    selectedCycleName: '',
    autoRefreshRunning: false,
    autoRefreshStep: 0,
    autoRefreshIterations: 0,
    ChargedAllClicked: false,
    generatePdf: null,
    showRefreshButton: false,
    showChargeAllButton: false
  }

  componentDidMount() {
    this.props.dispatch(getList('charge_status', getChargeStatusQuery()));
    this.props.dispatch(getCyclesSchedule());
  }

  componentDidUpdate() {
    const { cycleAdditionalData } = this.props;
    const { autoRefreshRunning, showRefreshButton } = this.state;
    if (!showRefreshButton && !autoRefreshRunning && cycleAdditionalData.get('cycle_status', '') === 'running') {
      this.initAutoRefresh();
    }
  }

  componentWillUnmount() {
    this.unsetAutoRefresh();
    clearTimeout(this.timerAutoRefreshChargingStatus);
    clearTimeout(this.timerRefreshAfterRun);
    this.clearData();
  }

  /** Init Functions */
  initAutoRefresh = () => {
    this.unsetAutoRefresh();
    this.setState(() => ({
      autoRefreshRunning: true,
      autoRefreshIterations: 0,
      autoRefreshStep: 0,
    }));
    this.timerAutoRefresh = setTimeout(this.runAutoRefresh, RunCycle.refreshSteps[0].timeout);
  }

  initAutoRefreshChargingStatus = () => {
    this.setState(() => ({ ChargedAllClicked: true }));
    clearTimeout(this.timerAutoRefreshChargingStatus);
    this.timerAutoRefreshChargingStatus = setTimeout(() =>
      this.runAutoRefreshChargingStatus(true), 10000);
  }

  /** Functions */
  clearData = () => {
    this.props.dispatch(clearList('cycles_list'));
    this.props.dispatch(clearList('cycle_data'));
    this.props.dispatch(clearList('charge_status'));
    this.props.dispatch(clearList('charge_status_refresh'));
    this.props.dispatch(clearList('billrunInvoices'));
    this.props.dispatch(clearList('cycles_schedule'));
  }

  unsetAutoRefresh = () => {
    clearTimeout(this.timerAutoRefresh);
  }

  runAutoRefreshChargingStatus = (firstTime = false) => {
    const { chargeStatusRefreshed } = this.props;
    clearTimeout(this.timerAutoRefreshChargingStatus);
    if (!firstTime && chargeStatusRefreshed.get('start_date', null) === null) {
      this.setState(() => ({ ChargedAllClicked: false }));
      return;
    }
    this.props.dispatch(getList('charge_status_refresh', getOperationsQuery()));
    this.timerAutoRefreshChargingStatus = setTimeout(this.runAutoRefreshChargingStatus, 10000);
  }

  runAutoRefresh = () => {
    const { cycleAdditionalData } = this.props;
    this.props.dispatch(clearItems('billruns'));
    if (cycleAdditionalData.get('cycle_status', '') !== 'running') {
      this.unsetAutoRefresh();
      this.setState(() => ({ autoRefreshRunning: false }));
      if (cycleAdditionalData.get('cycle_status', '') === 'finished') {
        const { selectedCycleName } = this.state;
        this.onChangeSelectedCycle(selectedCycleName);
      }
      return;
    }
    this.reloadCycleData();
    const { autoRefreshIterations, autoRefreshStep } = this.state;
    const refreshStep = RunCycle.refreshSteps[autoRefreshStep];
    this.unsetAutoRefresh();
    if (autoRefreshIterations < refreshStep.iterations - 1) {
      this.setState(() => ({ autoRefreshIterations: autoRefreshIterations + 1 }));
      this.timerAutoRefresh = setTimeout(this.runAutoRefresh, refreshStep.timeout);
    } else {
      const newAutoRefreshStep = autoRefreshStep + 1;
      if (newAutoRefreshStep >= RunCycle.refreshSteps.length) {
        this.setState(() => ({ showRefreshButton: true, autoRefreshRunning: false }));
        return;
      }
      const newRefreshStep = RunCycle.refreshSteps[newAutoRefreshStep];
      this.timerAutoRefresh = setTimeout(this.runAutoRefresh, newRefreshStep.timeout);
      this.setState(() => ({
        autoRefreshStep: newAutoRefreshStep,
        autoRefreshIterations: 0,
      }));
    }
  }

  runCycle = (rerun = false) => {
    this.props.dispatch(clearItems('billruns'));
    const { selectedCycle } = this.state;
    const isGeneratePdf = this.getIsGeneratePdf();
    this.props.dispatch(runBillingCycle(selectedCycle.get('billrun_key', ''), rerun, isGeneratePdf))
      .then((response) => {
        if (response.status) {
          this.timerRefreshAfterRun = setTimeout(this.reloadCycleData, 1000);
        }
      });
  }

  resetCycle = () => {
    this.props.dispatch(clearItems('billruns'));
    const { selectedCycle } = this.state;
    this.props.dispatch(runResetCycle(selectedCycle.get('billrun_key', '')))
      .then((response) => {
        if (response.status) {
          this.timerRefreshAfterRun = setTimeout(this.reloadCycleData, 1000);
        }
      });
  }

  clearCycleData = () => {
    this.props.dispatch(clearList('cycle_data'));
  }

  reloadCycleData = (selectedCycle = this.state.selectedCycle) => {
    this.clearCycleData();
    const selectedBillrunKey = selectedCycle.get('billrun_key', '');
    if (selectedBillrunKey === '') {
      return;
    }
    this.props.dispatch(getList('cycle_data', getCycleQuery(selectedBillrunKey)));
  }

  isChargingStatusProcessing = () => {
    const { chargeStatusRefreshed } = this.props;
    const { ChargedAllClicked } = this.state;
    const processing = chargeStatusRefreshed.get('start_date', null) !== null;
    return ChargedAllClicked || processing;
  }

  /** Getters Functions */

  getIsGeneratePdf = () => {
    const { generatePdf } = this.state;
    const { cycleAdditionalData } = this.props;
    return (generatePdf !== null) ? generatePdf : cycleAdditionalData.get('generate_pdf', true);
  }

  getCycleData = (cycleName) => {
    const selectedCycle = Map({ billrun_key: cycleName });
    this.reloadCycleData(selectedCycle);
    return selectedCycle;
  }

  getStatusStyle = (status) => {
    switch (status) {
      case 'to_run':
      case 'to_rerun':
        return 'info';
      case 'running':
      case 'current':
        return 'primary';
      case 'future':
        return 'warning';
      case 'finished':
      case 'confirmed':
        return 'success';
      default:
        return 'default';
    }
  }

  getSelectedCycleStatus = () => {
    const { cycleAdditionalData } = this.props;
    const { selectedCycle } = this.state;
    return cycleAdditionalData.get('cycle_status', selectedCycle.get('cycle_status', ''));
  }

  getScheduledJobForSelectedCycle = () => {
    const { cyclesSchedule } = this.props;
    const { selectedCycle } = this.state;
    const billrunKey = selectedCycle.get('billrun_key', '');

    if (!billrunKey || !List.isList(cyclesSchedule)) {
      return null;
    }

    let result = null;
    let resultSchedule = null;

    cyclesSchedule.forEach((job) => {
      if (Number(job.get('cancelled', 0)) === 1) {
        return;
      }

      const jobBillrunKey = job.getIn(
        ['body', 'config', 'billrun_key'],
        ''
      );

      if (jobBillrunKey !== billrunKey) {
        return;
      }

      const schedule = moment(job.get('schedule', null));

      if (!schedule.isValid() || !schedule.isAfter(moment())) {
        return;
      }

      if (resultSchedule === null || schedule.isBefore(resultSchedule)) {
        result = job;
        resultSchedule = schedule;
      }
    });

    return result;
  }

  getNextScheduledJob = () => {
    const { cyclesSchedule } = this.props;

    if (!List.isList(cyclesSchedule)) {
      return null;
    }

    const now = moment();
    let result = null;
    let resultSchedule = null;

    cyclesSchedule.forEach((job) => {
      if (Number(job.get('cancelled', 0)) === 1) {
        return;
      }

      const schedule = moment(job.get('schedule', null));

      if (!schedule.isValid() || !schedule.isAfter(now)) {
        return;
      }

      if (resultSchedule === null || schedule.isBefore(resultSchedule)) {
        result = job;
        resultSchedule = schedule;
      }
    });

    return result;
  }

  getScheduleThresholdDate = () => {
    const { chargingDay } = this.props;
    const chargingDayNumber = Number.isFinite(chargingDay)
      ? chargingDay
      : 1;

    const today = moment().startOf('day');
    const chargingDate = moment().startOf('day').date(chargingDayNumber);

    if (!chargingDate.isAfter(today, 'day')) {
      chargingDate.add(1, 'month');
    }

    return chargingDate.subtract(10, 'days');
  }

  getAllowCurrentCycleSchedule = () =>
    moment().isSameOrAfter(this.getScheduleThresholdDate(), 'day');

  isSelectedCycleWithWorkers = () => {
    const { cycleAdditionalData } = this.props;
    return cycleAdditionalData.get('job_md5', '').length > 0;
  }

  getHeaderActions = () => {
    const { chargeStatus } = this.props;
    const { showRefreshButton, showChargeAllButton } = this.state;
    const selectedCycleStatus = this.getSelectedCycleStatus();
    let disabledChargeAllButton = true;
    let titleChargeAllButton = 'Charge is running...';
    if (this.isChargingStatusProcessing()) {
      disabledChargeAllButton = true;
      titleChargeAllButton = 'Processing...';
    } else if (chargeStatus.get('status', false)) {
      disabledChargeAllButton = false;
      titleChargeAllButton = 'Charge All';
    }

    return ([{
      label: 'Refresh',
      onClick: this.reloadCycleData,
      show: showRefreshButton && ['running'].includes(selectedCycleStatus),
      type: 'refresh',
      actionStyle: 'primary',
      actionSize: 'xsmall'
    }, {
      label: titleChargeAllButton,
      onClick: this.onClickChargeAll,
      enable: !disabledChargeAllButton,
      show: showChargeAllButton,
      showIcon: false,
      actionStyle: 'primary',
      actionSize: 'xsmall'
    }]);
  }

  getRunCycleActions = () => {
    const { isWorkers } = this.props;
    const selectedCycleStatus = this.getSelectedCycleStatus();
    const hasScheduleForSelected = !!this.getScheduledJobForSelectedCycle();
    const hasAnyScheduledCycle = !!this.getNextScheduledJob();
    const allowCurrentCycleSchedule = this.getAllowCurrentCycleSchedule();
    const isCurrentCycle = selectedCycleStatus === 'current';
    return ([{
      label: 'Run!',
      onClick: this.onClickRun,
      show: ['to_run'].includes(selectedCycleStatus) && !isWorkers,
      type: 'start',
      actionStyle: 'primary',
      actionSize: 'small',
      enable: !hasAnyScheduledCycle,
    }, {
      label: 'Run!',
      onClick: this.onClickPartialRun,
      show: ['to_run'].includes(selectedCycleStatus) && isWorkers,
      type: 'start',
      actionStyle: 'primary',
      actionSize: 'small',
      enable: !hasAnyScheduledCycle,
    }, {
      label: 'Re-run',
      onClick: this.onClickRerun,
      show: ['finished', 'to_rerun'].includes(selectedCycleStatus) && !isWorkers,
      type: 're-start',
      actionStyle: 'primary',
      actionSize: 'small',
    }, {
      label: 'Re-run',
      onClick: this.onClickPartialRerun,
      show: ['finished', 'to_rerun'].includes(selectedCycleStatus) && isWorkers,
      type: 're-start',
      actionStyle: 'primary',
      actionSize: 'small',
    }, {
      label: 'Reset',
      onClick: this.onClickReset,
      show: ['finished'].includes(selectedCycleStatus),
      type: 'reset',
      actionStyle: 'primary',
      actionSize: 'small',
    }, {
      label: 'Schedule',
      onClick: this.onClickSchedule,
      show: ['to_run', 'current'].includes(selectedCycleStatus),
      type: 'move',
      actionStyle: 'default',
      actionSize: 'small',
      enable: !hasAnyScheduledCycle && (!isCurrentCycle || allowCurrentCycleSchedule),
    }, {
      label: 'Cancel schedule',
      onClick: this.onClickCancelSchedule,
      show: hasScheduleForSelected,
      type: 'remove',
      actionStyle: 'danger',
      actionSize: 'small',
    }]);
  }

  /** Action (On..) Functions */
  onClickReset = () => {
    const { cycleAdditionalData } = this.props;
    const confirm = {
      type: 'confirm',
      message: `Are you sure you want to reset ${getCycleName(cycleAdditionalData)}?`,
      children: <p className="text-center"><Label variant="danger">Cycle data will be reset (except for confirmed invoices)</Label></p>,
      onOk: this.resetCycle,
      labelOk: 'Reset',
    };
    this.props.dispatch(showConfirmModal(confirm));
  }

  onClickRerun = () => {
    const { cycleAdditionalData } = this.props;
    const confirm = {
      type: 'confirm',
      message: `Are you sure you want to re-run ${getCycleName(cycleAdditionalData)}?`,
      children: <p className="text-center"><Label variant="danger">Cycle data will be reset (except for confirmed invoices)</Label></p>,
      onOk: this.onRerun,
      labelOk: 'ReRun!',
    };
    this.props.dispatch(showConfirmModal(confirm));
  }

  onClickPartialRerun = () => {
    this.onClickPartialRun(true);
  }

  onClickChargeAll = () => {
    const confirm = {
      type: 'confirm',
      message: 'Are you sure you want to run a "Charge All" request?',
      children: <p className="text-center"><Label variant="danger">The action will charge all customers</Label></p>,
      onOk: this.onChargeAll,
      labelOk: 'Run',
    };
    this.props.dispatch(showConfirmModal(confirm));
  }

  onClickRun = () => {
    const confirm = {
      type: 'confirm',
      message: `Are you sure you want run cycle ${getCycleName(this.props.cycleAdditionalData)}`,
      onOk: this.runCycle,
      labelOk: 'Run',
    };
    this.props.dispatch(showConfirmModal(confirm));
  }

  onClickSchedule = () => {
    const config = {
      title: `Are you sure you want Schedule Run cycle ${getCycleName(this.props.cycleAdditionalData)}`,
      skipConfirmOnClose: false,
      onOk: this.onSchedule,
      labelOk: 'Schedule Run',
    };

    return this.props.dispatch(showFormModal(Map({
      include: [],
      exclude: [],
      isRerun: false,
      isSchedule: true,
    }), PartialForm, config));
  }

  onSchedule = (settings) => {
    const schedule = moment(settings.get('schedule', null));

    if (!schedule.isValid() || !schedule.isAfter(moment())) {
      this.props.dispatch(
        setFormModalError('schedule', 'Select a future date and time')
      );
      return false;
    }

    return this.onPartialRun(settings);
  }

  onClickCancelSchedule = () => {
    const scheduledJob = this.getScheduledJobForSelectedCycle();

    if (!scheduledJob) {
      return;
    }

    const jobMd5 = scheduledJob.get('md5', '');

    if (!jobMd5) {
      return;
    }

    const confirm = {
      type: 'delete',
      message: `Are you sure you want to cancel schedule for cycle ${getCycleName(this.props.cycleAdditionalData)}?`,
      onOk: () => this.props.dispatch(cancelCycleSchedule(jobMd5)),
      labelOk: 'Cancel schedule',
    };

    this.props.dispatch(showConfirmModal(confirm));
  }

  onClickPartialRun = (isRerun = false) => {
    const config = {
      title: `Are you sure you want run cycle ${getCycleName(this.props.cycleAdditionalData)}`,
      skipConfirmOnClose: false,
      onOk: this.onPartialRun,
      labelOk: 'Run',
    };
    return this.props.dispatch(showFormModal(Map({
      include: [],
      exclude: [],
      isRerun: isRerun
    }), PartialForm, config));
  }

  onChangeSelectedCycle = (selectedCycleName) => {
    this.props.dispatch(clearItems('billruns')); // refetch items list because item was (changed in / added to) list
    this.unsetAutoRefresh();
    this.setState(() => ({
      selectedCycle: this.getCycleData(selectedCycleName),
      selectedCycleName,
    }));
  }

  onPartialRun = (settings) => {
    const { selectedCycle } = this.state;
    const isGeneratePdf = this.getIsGeneratePdf();
    this.props.dispatch(clearItems('billruns'));
    const include = settings.get('include', []);
    const exclude = settings.get('exclude', []);
    const schedule = settings.get('schedule', null);
    return this.props.dispatch(runBillingCycleWithWorkers(selectedCycle.get('billrun_key', ''), isGeneratePdf, include, exclude, schedule))
      .then((response) => {
        if (response.status) {
          this.timerRefreshAfterRun = setTimeout(this.reloadCycleData, 1000);
          this.props.dispatch(getCyclesSchedule());
        }
      });
  }

  onChangePdfGenerate = (e) => {
    const { value } = e.target;
    this.setState(() => ({ generatePdf: value }));
  }

  onChargeAll = () => {
    this.initAutoRefreshChargingStatus();
    this.props.dispatch(chargeAllCycle());
  }

  onRerun = () => {
    this.runCycle(true);
  }

  /** Render Functions */
  renderPanelHeader = () => (
    <Row>
      <Col sm={12} >
        <div className="pull-left">
          <h4>
            Run a billing cycle
          </h4>
        </div>
        <div className="pull-right mt10">
          <Actions actions={this.getHeaderActions()} />
        </div>
      </Col>
    </Row>
  );

  render() {
    const { selectedCycle, selectedCycleName } = this.state;
    const { cycleAdditionalData, isWorkers } = this.props;

    const isCycleWithWorkers = this.isSelectedCycleWithWorkers();
    const completionPercentage = cycleAdditionalData.get('completion_percentage', false);
    const confirmationPercentage = cycleAdditionalData.get('confirmation_percentage', false);
    const cycleStatus = this.getSelectedCycleStatus();
    const billrunKey = selectedCycle.get('billrun_key', '');
    const shouldDisplayBillrunData = List(['running', 'finished', 'confirmed', 'to_rerun']).contains(this.getSelectedCycleStatus());
    const showConfirmAllButton = cycleStatus === 'finished';
    const showGeneratePdf = ['finished', 'to_run'].includes(cycleStatus);
    const isCycleConfirmed = cycleStatus === 'confirmed';
    const isGeneratePdf = this.getIsGeneratePdf();
    const startDate = isCycleWithWorkers
      ? moment(cycleAdditionalData.getIn(['entry', 'start_time'], ''))
      : moment(cycleAdditionalData.get('start_date', selectedCycle.get('start_date', '')));
    const endDate = isCycleWithWorkers
      ? moment(cycleAdditionalData.getIn(['entry', 'end_time'], ''))
      : moment(cycleAdditionalData.get('end_date', selectedCycle.get('end_date', '')));
    const baseFilter = {
      billrun_key: billrunKey,
    };
    const scheduledJob = this.getScheduledJobForSelectedCycle();
    const nextScheduledJob = this.getNextScheduledJob();
    const hasAnyScheduledCycle = !!nextScheduledJob;

    const scheduledCycleKeyGlobal = nextScheduledJob
      ? nextScheduledJob.getIn(['body', 'config', 'billrun_key'], '')
      : '';

    let scheduledAtLabel = '';

    if (scheduledJob) {
      const scheduleMoment = moment(scheduledJob.get('schedule', null));

      if (scheduleMoment.isValid()) {
        scheduledAtLabel =
          `Scheduled to run on ${scheduleMoment.format('DD/MM/YY HH:mm')}`;
      }
    }

    const allowCurrentCycleSchedule = this.getAllowCurrentCycleSchedule();
    const thresholdDate = this.getScheduleThresholdDate();

    const scheduledCycleMessage =
      `Cycle ${scheduledCycleKeyGlobal} is scheduled. `
      + 'Until it is cancelled or done another cycle cannot run.';

    const thresholdMessage =
      'It will be possible to schedule this cycle only from the '
      + `${thresholdDate.date()}th of the month.`;

    return (
      <div className="run-cycle">
        <Row>
          <Col lg={12}>
            <Panel header={this.renderPanelHeader()}>
              <Form className="form-horizontal">
                <FormGroup>
                  <Col sm={3} lg={2} as={ControlLabel}>Select cycle</Col>
                  <Col sm={6} lg={6}>
                    <CyclesSelector
                      onChange={this.onChangeSelectedCycle}
                      statusesToDisplay={List(['past', 'present'])}
                      selectedCycles={selectedCycleName}
                      timeStatus={true}
                    />
                    {scheduledAtLabel && (
                      <div className="mt5 text-muted">
                        {scheduledAtLabel}
                      </div>
                    )}
                  </Col>
                </FormGroup>
                <FormGroup>
                  <Col sm={3} lg={2} as={ControlLabel}>Status</Col>
                  <Col sm={6} lg={6}>
                    {cycleStatus === '' 
                      ? <Field value="-" editable={false} />
                      : (
                        <span className={`label label-${this.getStatusStyle(cycleStatus)} non-editable-field`}>
                          {cycleStatus.toUpperCase()}
                        </span>
                      )
                    }
                  </Col>
                </FormGroup>
                <FormGroup>
                  <Col sm={3} lg={2} as={ControlLabel}>
                    {isWorkers ? 'Process start time' : 'Start date'}
                  </Col>
                  <Col sm={6} lg={6}>
                    {startDate.isValid() 
                      ? <Field fieldType="datetime" value={startDate} editable={false} />
                      : <Field value="-" editable={false} />
                    }
                  </Col>
                </FormGroup>
                <FormGroup>
                  <Col sm={3} lg={2} as={ControlLabel}>
                    {isWorkers ? 'Process end time' : 'End date'}
                  </Col>
                  <Col sm={6} lg={6}>
                  {endDate.isValid() 
                    ? <Field fieldType="datetime" value={endDate} editable={false} />
                    : <Field value="-" editable={false} />
                  }
                  </Col>
                </FormGroup>
                <FormGroup>
                  <Col sm={3} lg={2} as={ControlLabel}>Last Run Completion percentage</Col>
                  <Col sm={6} lg={6}>
                    { isNumber(completionPercentage)
                      ? <Field fieldType="percentage" value={completionPercentage / 100} editable={false} />
                      : <Field value="-" editable={false} />
                    }
                  </Col>
                </FormGroup>
                <FormGroup>
                  <Col sm={3} lg={2} as={ControlLabel}>Confirmation percentage</Col>
                  <Col sm={6} lg={6}>
                    { isNumber(confirmationPercentage)
                      ? <Field fieldType="percentage" value={confirmationPercentage / 100} editable={false} />
                      : <Field value="-" editable={false} />
                    }
                  </Col>
                </FormGroup>
                { isWorkers && (
                  <FormGroup>
                    <Col sm={3} lg={2} as={ControlLabel}>Total Generated Invoices</Col>
                    <Col sm={6} lg={6}>
                      <Field value={cycleAdditionalData.get('generated_invoices', '-')} editable={false} />
                    </Col>
                  </FormGroup>
                )}
                <FormGroup>
                  <Col sm={3} lg={2} as={ControlLabel} />
                  <Col sm={6} lg={6}>
                    <div className="pull-left">
                      <Actions actions={this.getRunCycleActions()} />
                    </div>
                    <div className="pull-right mt10">
                      { showGeneratePdf && (
                        <Field fieldType="checkbox" value={isGeneratePdf} onChange={this.onChangePdfGenerate} label="Generate PDF invoices" />
                      )}
                    </div>
                  </Col>
                </FormGroup>
                {hasAnyScheduledCycle && ['to_run', 'current'].includes(cycleStatus) && (
                  <FormGroup>
                    <Col sm={3} lg={2} as={ControlLabel} />
                    <Col sm={6} lg={6}>
                      <div className="text-muted">
                        <small>{scheduledCycleMessage}</small>
                      </div>
                    </Col>
                  </FormGroup>
                )}

                {!hasAnyScheduledCycle
                  && !allowCurrentCycleSchedule
                  && billrunKey !== ''
                  && cycleStatus === 'current' && (
                  <FormGroup>
                    <Col sm={3} lg={2} as={ControlLabel} />
                    <Col sm={6} lg={6}>
                      <div className="text-muted">
                        <small>{thresholdMessage}</small>
                      </div>
                    </Col>
                  </FormGroup>
                )}
              </Form>
              {shouldDisplayBillrunData && (
                <CycleData
                  billrunKey={billrunKey}
                  selectedCycle={cycleAdditionalData}
                  baseFilter={baseFilter}
                  reloadCycleData={this.reloadCycleData}
                  showConfirmAllButton={showConfirmAllButton}
                  isCycleConfirmed={isCycleConfirmed}
                  isWorkers={isWorkers}
                />
              )}
            </Panel>
          </Col>
        </Row>
      </div>
    );
  }
}

const mapStateToProps = (state, props) => ({
  cycleAdditionalData: state.list.get('cycle_data', List()).get(0) || Map(),
  chargeStatus: state.list.get('charge_status', List()).get(0) || Map(),
  chargeStatusRefreshed: state.list.get('charge_status_refresh', List()).get(0) || Map(),
  isWorkers: isWorkersSelector(state, props),
  cyclesSchedule: state.list.get('cycles_schedule', List()),
  chargingDay: chargingDaySelector(state, props),
});

export default connect(mapStateToProps)(RunCycle);
