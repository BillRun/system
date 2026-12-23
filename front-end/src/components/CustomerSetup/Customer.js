import React, { Component } from 'react';
import PropTypes from 'prop-types';
import withRouter from '@/common/withRouter';
import { Link } from 'react-router-dom';
import { connect } from 'react-redux';
import Immutable, { List } from 'immutable';
import moment from 'moment';
import { Form, Col, Button, Row } from 'react-bootstrap';
import { ControlLabel, FormGroup } from '@/common/BootstrapCompat';
import getSymbolFromCurrency from 'currency-symbol-map';
import classNames from 'classnames';
import Field from '@/components/Field';
import Help from '@/components/Help';
import { EntityFields } from '@/components/Entity';
import { ConfirmModal, Actions, WithTooltip } from '@/components/Elements';
import OfflinePayment from '@/components/Payments/OfflinePayment';
import CyclesSelector from '@/components/Cycle/CyclesSelector';
import Credit from '@/components/Credit/Credit';
import SubscriptionServicesDetails from './SubscriptionElements/SubscriptionServicesDetails.js';
import ExternalIdField from './ExternalIdField';
import { currencySelector, paymentGatewaysSelector, isExternalIdsAcceptedSelector } from '@/selectors/settingsSelector';
import { getSettings } from '@/actions/settingsActions';
import { rebalanceAccount, getCollectionDebt } from '@/actions/customerActions';
import { showConfirmModal } from '@/actions/guiStateActions/pageActions';
import { buildRequestUrl } from '@/common/Api';
import { getExpectedInvoiceQuery, getCyclesQuery } from '@/common/ApiQueries';
import {
  getConfig,
  getItemDateValue,
  getServiceType,
  plansOrServicesToSelectOptions,
} from '@/common/Util';
import { getList, clearList } from '@/actions/listActions';
import {
  updateEntityField,
} from '@/actions/entityActions';

class Customer extends Component {

  static propTypes = {
    dispatch: PropTypes.func.isRequired,
    customer: PropTypes.instanceOf(Immutable.Map),
    originalCustomer: PropTypes.instanceOf(Immutable.Map),
    allServices: PropTypes.instanceOf(Immutable.List),
    supportedGateways: PropTypes.instanceOf(Immutable.List),
    onChangePaymentGateway: PropTypes.func.isRequired,
    onChange: PropTypes.func.isRequired,
    onRemoveField: PropTypes.func.isRequired,
    action: PropTypes.string,
    currency: PropTypes.string,
    payment_gateways: PropTypes.object.isRequired,
    cycles: PropTypes.instanceOf(List),
    isExternalIdsAccepted: PropTypes.bool,
  };

  static defaultProps = {
    action: 'create',
    currency: '',
    customer: Immutable.Map(),
    originalCustomer: Immutable.Map(),
    allServices: Immutable.List(),
    supportedGateways: Immutable.List(),
    payment_gateways: undefined,
    cycles: List(),
    isExternalIdsAccepted: false,
  };

  static actionButtonStyle = { minWidth: 250, display: 'block' };

  state = {
    showRebalanceConfirmation: false,
    showOfflinePayement: false,
    debt: null,
    selectedCyclesNames: '',
    expectedCyclesNames: '',
    showCreditCharge: false,
  };

  componentDidMount() {
    const { action } = this.props;
    if (action !== 'create') {
      this.initDebt();
    }
    this.props.dispatch(getSettings('payment_gateways'));
    this.props.dispatch(getList('cycles_list', getCyclesQuery("","",true,false)));
  }

  componentWillUnmount() {
    this.props.dispatch(clearList('cycles_list'));
  }

  initDebt = () => {
    const { customer } = this.props;
    const aid = customer.get('aid', null);
    this.props.dispatch(getCollectionDebt(aid))
      .then((response) => {
        if (response.status && response.data && response.data.balance) {
          this.setState({ debt: response.data.balance.total });
        }
      });
  }

  initService = (serviceName) => {
    const { customer, originalCustomer, allServices } = this.props;
    const type = getServiceType(allServices.find(option => option.get('name', '') === serviceName));
    const tomorrow = moment().add(1, 'day').format('YYYY-MM-DD');
    const to = getItemDateValue(customer, 'to').format('YYYY-MM-DD');
    const newService = Immutable.Map({ name: serviceName, from: tomorrow, to });
    const originServices = originalCustomer.get('services', Immutable.List()) || Immutable.List();
    const existingService = originServices.find(originService => originService.get('name', '') === serviceName);

    switch (type) {
      case 'quantitative': {
        return (existingService && existingService.get('quantity', '') === 1) ? existingService : newService.set('quantity', 1);
      }
      case 'balance_period': {
        return newService.setIn(['ui_flags', 'balance_period'], true);
      }
      default: {
        return newService;
      }
    }
  }

  createImmediateInvoice = () => {
    const { customer } = this.props;
    this.props.dispatch(updateEntityField('immediate-invoice', 'customer', customer));
    this.props.router.push('/immediate-invoice');
  }

  checkSelectedCyclesStatus = () => {
    const { selectedCyclesNames } = this.state;
    const { cycles} = this.props;
    const selectedCycles = selectedCyclesNames.split(',');
    const selectedCyclesDetails = cycles.filter(cycle => selectedCycles.includes(cycle.get('billrun_key', ''))).map(selectedCycleDetails => selectedCycleDetails.get('cycle_status',''));
    if (selectedCyclesDetails.includes('finished') || selectedCyclesDetails.includes('confirmed')|| selectedCyclesDetails.includes('to_rerun')){
      this.renderConfirmMessageRebalanceClosedCycles();
    } else {
      this.onRebalanceConfirmationOk();
    }
  }

  getPaymentGatewaysActions = () => {
    const { customer, payment_gateways } = this.props;
    const hasPaymentGateway = !(customer.getIn(['payment_gateway', 'active'], Immutable.Map()).isEmpty());
    return ([{
      type: 'add',
      label: 'Add ',
      onClick: this.props.onChangePaymentGateway,
      show: !hasPaymentGateway,
      actionStyle: 'primary',
      actionSize: 'xsmall',
      enable: !payment_gateways.isEmpty(),
    }, {
      type: 'edit',
      label: 'Change',
      onClick: this.props.onChangePaymentGateway,
      actionStyle: 'primary',
      actionSize: 'xsmall',
      show: hasPaymentGateway,
    }, {
      type: 'remove',
      label: 'Remove',
      onClick: this.onClickRemovePaymentGateway,
      actionStyle: 'danger',
      actionSize: 'xsmall',
      show: hasPaymentGateway && false, // button hardcoded hidden - remove '&& false' to unhide from ui
    }]);
  }

  getServiceStartMinDate = () => {
    const { customer } = this.props;
    const revisionFrom = getItemDateValue(customer, 'from');
    const revisionCreationTime = getItemDateValue(customer, 'creation_time', revisionFrom);
    return moment.max(revisionFrom, revisionCreationTime);
  }

  onClickRemovePaymentGateway = (customer) => {
    const paymentGatewayName = customer.getIn(['payment_gateway', 'active', 'name'], 'payment gateway');
    const confirm = {
      message: `Are you sure you want to remove ${paymentGatewayName}`,
      onOk: this.onRemovePaymentGateway,
      type: 'delete',
      labelOk: 'Remove',
    };
    this.props.dispatch(showConfirmModal(confirm));
  }

  onClickRebalance = () => {
    this.setState({ showRebalanceConfirmation: true });
  }

  onRebalanceConfirmationClose = () => {
    this.setState({ showRebalanceConfirmation: false, selectedCyclesNames: '' });
  }

  onRebalanceConfirmationOk = () => {
    const { customer } = this.props;
    const { selectedCyclesNames } = this.state;
    this.props.dispatch(rebalanceAccount(customer.get('aid'), selectedCyclesNames));
    this.onRebalanceConfirmationClose();
  }

  onClickOfflinePayment = () => {
    this.setState({ showOfflinePayement: true });
  }

  onCloseOfflinePayment = () => {
    this.setState({ showOfflinePayement: false });
    this.initDebt();
  }

  onChangeSelectedCycle = (selectedCyclesNames) => {
    this.setState({ selectedCyclesNames });
  }

  onChangeExpectedCycle = (expectedCyclesNames) => {
    this.setState({ expectedCyclesNames });
  }

  onClickExpectedInvoice = () => {
    const { customer } = this.props;
    const { expectedCyclesNames } = this.state;
    const query = getExpectedInvoiceQuery(customer.get('aid'), expectedCyclesNames);
    window.open(buildRequestUrl(query));
  }

  onShowCreditCharge = () => {
    this.setState({ showCreditCharge: true });
  }

  onCloseCreditCharge = () => {
    this.setState({ showCreditCharge: false });
  }

  onChangeServiceDetails = (index, key, value) => {
    const path = Array.isArray(key) ? key : [key];
    this.props.onChange(['services', index, ...path], value);
  }

  onChangeService = (services) => {
    const { customer } = this.props;
    if (!services.length) {
      this.props.onChange(['services'], Immutable.List());
      return;
    }
    const servicesNames = Immutable.Set(services.split(','));
    const originServices = customer.get('services', Immutable.List()) || Immutable.List();
    const originServicesNames = Immutable.Set(originServices.map(originService => originService.get('name', '')));

    const addedServices = servicesNames.filter(item => !originServicesNames.has(item));
    const removedServices = originServicesNames.filter(item => !servicesNames.has(item));

    if (addedServices.size) {
      addedServices.forEach((newServiceName) => { this.onAddService(newServiceName); });
    }
    if (removedServices.size) {
      removedServices.forEach((removeService) => {
        originServices.forEach((originService, index) => {
          if (originService.get('name', '') === removeService) {
            this.onRemoveService(index);
          }
        });
      });
    }
  }

  onRemoveService = (index) => {
    const { customer } = this.props;
    const services = customer.get('services', Immutable.List()) || Immutable.List();
    const newServices = services.delete(index);
    this.props.onChange(['services'], newServices);
  }

  onAddService = (name) => {
    const { customer } = this.props;
    const newService = this.initService(name);
    const services = customer.get('services', Immutable.List()) || Immutable.List();
    const newServices = services.push(newService);
    this.props.onChange(['services'], newServices);
  }

  onRemovePaymentGateway = () => {
    this.props.onChange(['payment_gateway', 'active'], Immutable.Map());
  }

  renderPaymentGatewayLabel = () => {
    const { customer, supportedGateways } = this.props;
    let customerPgName = customer.getIn(['payment_gateway', 'active', 'instance_name'], '');
    if (!customerPgName) {
      customerPgName = customer.getIn(['payment_gateway', 'active', 'name'], '');
    }
    const cardToken = customer.getIn(['payment_gateway', 'active', 'card_token'], '');
    const card_expiration = String(customer.getIn(['payment_gateway', 'active', 'card_expiration'], ''))
      .replace(/^(\d{2})(\d{2})$/, '$1/20$2');
    const fourDigits = customer.getIn(['payment_gateway', 'active', 'four_digits'], '');
    const tooltipText = <p>Card Number **** {fourDigits}<br/>Expiration Date: {card_expiration}</p>;
    const pg = supportedGateways.filter(item => customerPgName === item.get('name'));
    const pgDetails = ((!pg.isEmpty() && pg.get(0).get('image_url', ''))
      ? <span>
          <img src={`${getConfig(['env','serverApiUrl'], '')}/${pg.get(0).get('image_url', '')}`} height="30" alt={pg.get(0).get('title', customerPgName)} /> {pg.get(0).get('title', customerPgName)}
        </span>
      : customerPgName
    );
    
    return (<>
      {pgDetails}
      <WithTooltip id={cardToken} helpText={tooltipText}>
        <i className="fa fa-info-circle active-blue clickable ml10"></i>
      </WithTooltip>
      </>
    );
  }

  renderChangePaymentGateway = () => {
    const { customer } = this.props;
    const hasPaymentGateway = !(customer.getIn(['payment_gateway', 'active'], Immutable.Map()).isEmpty());
    const label = hasPaymentGateway ? this.renderPaymentGatewayLabel() : 'None';
    return (
      <FormGroup controlId="payment_gateway">
        <Col as={ControlLabel} sm={3} lg={2}>
          Payment Gateway
        </Col>
        <Col sm={8} lg={9}>
          {label}
          <div className="inline ml10">
            <Actions actions={this.getPaymentGatewaysActions()} data={customer} />
          </div>
        </Col>
      </FormGroup>
    );
  }

  renderDebt = () => {
    const { currency } = this.props;
    const { debt } = this.state;
    const debtClass = classNames('non-editable-field', {
      'danger-red': debt > 0,
    });
    return debt !== null && (
      <FormGroup controlId="total_debt">
        <Col as={ControlLabel} sm={3} lg={2}>
          Total Debt
        </Col>
        <Col sm={8} lg={9}>
          <div className={debtClass}>{debt}{getSymbolFromCurrency(currency)}</div>
        </Col>
      </FormGroup>
    );
  }

  renderInCollection = () => {
    const { customer } = this.props;
    const dateFormat = getConfig('dateFormat', 'DD/MM/YYYY')
    if (customer.get('in_collection', false) === true || customer.get('in_collection', 0) === 1) {
      const fromDate = moment(customer.get('in_collection_from', '')).format(dateFormat);
      return (<p className="danger-red">In collection from {fromDate}</p>);
    }
    return null;
  }

  renderConfirmMessageRebalanceClosedCycles = () => {
    const { customer } = this.props;
    const confirm = {
      message:  `Are you sure you want to rebalance also lines from a closed cycle for account ${customer.get('aid')}?`,
      children: `You have chosen to rebalance lines from a closed cycle.
      Only unbilled lines belonging to this cycle will be rebalanced.`,
      onOk: this.onRebalanceConfirmationOk,
      type: 'confirm',
      labelOk: 'Yes',
    };
    this.props.dispatch(showConfirmModal(confirm));
  }

  renderRebalanceButton = () => {
    const { customer } = this.props;
    const { showRebalanceConfirmation, selectedCyclesNames } = this.state;
    const confirmationTitle = `Are you sure you want to rebalance account ${customer.get('aid')}?`;
    return (
      <div>
        <ConfirmModal onOk={this.checkSelectedCyclesStatus} onCancel={this.onRebalanceConfirmationClose} show={showRebalanceConfirmation} message={confirmationTitle} labelOk="Yes">
          <FormGroup>
            <Row>
              <Col sm={12} lg={12}>
                Rebalance operation will send all customer billing lines
                for recalculation price and bundles options.
                It can take few hours to finish the recalculations.
                Meanwhile lines pricing properties will be empty.
                <br />
                This operation is useful when an update is required with reference data
                (plans, products, services, etc) that raised non-desired pricing results.
                After fixing the reference data, the operation will recalculate the billing lines.
                <br /><br />
              </Col>
            </Row>
            <Row>
              <Col sm={3} lg={2} as={ControlLabel} className={'non-editable-field'}>Select cycle/s</Col>
              <Col sm={9} lg={8}>
                <CyclesSelector
                  onChange={this.onChangeSelectedCycle}
                  statusesToDisplay={Immutable.List(['current', 'to_run', 'finished', 'confirmed', 'to_rerun'])}
                  selectedCycles={selectedCyclesNames}
                  multi={true}
                />
              </Col>
            </Row>
          </FormGroup>
        </ConfirmModal>
        <Button size="sm" variant="primary" className="mb10" style={Customer.actionButtonStyle} onClick={this.onClickRebalance}>Rebalance</Button>
        <Button size="sm" variant="primary" className="mb10" style={Customer.actionButtonStyle} onClick={this.createImmediateInvoice}>Create an Immediate Charge Invoice</Button>
        <Button size="sm" variant="primary" style={Customer.actionButtonStyle} onClick={this.createRefundInvoice}>Create an Immediate Refund Invoice</Button>
      </div>
    );
  }

  renderOfflinePaymentsButton = () => {
    const { customer } = this.props;
    const { showOfflinePayement, debt } = this.state;
    const payerName = `${customer.get('firstname', '')} ${customer.get('lastname', '')}`;
    return (
      <FormGroup>
        <Col sm={8} lg={9} className="col-sm-offset-3 col-lg-offset-2" >
          <Button size="sm" variant="primary" style={{ marginTop: 12 }} onClick={this.onClickOfflinePayment}>Offline Payment</Button>
          { showOfflinePayement && (
            <OfflinePayment
              aid={customer.get('aid')}
              payerName={payerName}
              debt={debt}
              onClose={this.onCloseOfflinePayment}
            />
          )}
        </Col>
      </FormGroup>

    );
  }

  renderExpectedInvoiceButton = () => {
    const { expectedCyclesNames } = this.state;
    const apiDateTimeFormat = getConfig('apiDateTimeFormat', 'YYYY-MM-DD[T]HH:mm:ss.SSS[Z]');
    return (
      <span className="inline">
        , Or generate expected invoices for :
        <span className="inline" style={{ verticalAlign: 'middle', minWidth: 290, marginLeft: 5, marginRight: 5 }} >
          <CyclesSelector
            className="inline"
            onChange={this.onChangeExpectedCycle}
            statusesToDisplay={Immutable.List(['current', 'to_run', 'future'])}
            selectedCycles={expectedCyclesNames}
            multi={false}
            from={moment().subtract(6, 'month').format(apiDateTimeFormat)}
            to={moment().add(6, 'month').format(apiDateTimeFormat)}
            newestFirst={false}
          />
        </span>
        <Button size="sm" variant="primary" className="inline" disabled={!expectedCyclesNames} onClick={this.onClickExpectedInvoice}>Generate expected invoice</Button>
      </span>
    );
  }

  renderCreditCharge = () => {
    const { customer } = this.props;
    const { showCreditCharge } = this.state;
    const aid = customer.get('aid', null);
    return (
      <div>
        <Button size="sm" variant="primary" style={Customer.actionButtonStyle} className="mt10" onClick={this.onShowCreditCharge}>
          Manual charge / refund <Help contents="To the next monthly invoice" />
        </Button>
        { showCreditCharge && (<Credit aid={aid} onClose={this.onCloseCreditCharge} />) }
      </div>
    );
  }

  createImmediateInvoice = () => {
    const { customer } = this.props;
    this.props.dispatch(updateEntityField('charge-invoice', 'customer', customer));
    this.props.router.push('/immediate-invoice-charge');
  }

  createRefundInvoice = () => {
    const { customer } = this.props;
    this.props.dispatch(updateEntityField('refund-invoice', 'customer', customer));
    this.props.router.push('/immediate-invoice-refund');
  }

  onShowCreditCharge = () => {
    this.setState({ showCreditCharge: true });
  }

  onCloseCreditCharge = () => {
    this.setState({ showCreditCharge: false });
  }


  onChangeAid = (value) => {
    this.props.onChange(['aid'], value);
  }

  render() {
    const { customer, originalCustomer, action, allServices, isExternalIdsAccepted } = this.props;
    // the ID can be set only on create, it cannot change afterwards
    const showExternalId = action === 'create' && isExternalIdsAccepted;
    // in update mode wait for item before render edit screen
    if (action !== 'create' && typeof customer.getIn(['_id', '$id']) === 'undefined') {
      return (<div> <p>Loading...</p> </div>);
    }

    const services = customer.get('services', Immutable.List()) || Immutable.List();
    const servicesList = Immutable.Set(services.map(service => service.get('name', ''))).join(',');
    const originServices = originalCustomer.get('services', Immutable.List());
    const minStartDate = this.getServiceStartMinDate();
    const servicesOptions = plansOrServicesToSelectOptions(allServices).toJS();

    return (
      <div className="Customer">
        <Form className="form-horizontal">
          { showExternalId && (
            <ExternalIdField
              label="Customer ID"
              value={customer.get('aid')}
              onChange={this.onChangeAid}
            />
          )}
          <EntityFields
            entityName={['subscribers', 'account']}
            entity={customer}
            defaultHiddenFields={Immutable.List([
              'payment_gateway',
              'services',
              'issues_invoice',
              'is_payer',
              'parent_aid',
              ...(showExternalId ? ['aid'] : []),
            ])}
            onChangeField={this.props.onChange}
            onRemoveField={this.props.onRemoveField}
          />

          <FormGroup key="services">
            <Col as={ControlLabel} sm={3} lg={2}>Services</Col>
            <Col sm={8} lg={9}>
              <Field
                fieldType="select"
                multi={true}
                value={servicesList}
                options={servicesOptions}
                onChange={this.onChangeService}
                clearable={false}
                />
            </Col>
          </FormGroup>

          <SubscriptionServicesDetails
            subscriptionServices={services}
            originSubscriptionServices={originServices}
            servicesOptions={allServices}
            minStartDate={minStartDate}
            onChangeService={this.onChangeServiceDetails}
            onRemoveService={this.onRemoveService}
            onAddService={this.onAddService}
          />

          { (action !== 'create') && this.renderChangePaymentGateway() }
          { (action !== 'create') && this.renderOfflinePaymentsButton() }
          { (action !== 'create') && this.renderDebt() }

        </Form>
        {(action !== 'create') &&
          <div>
            <hr />
            { this.renderInCollection() }
            <div>See Customer <Link to={`/usage?base={"aid": ${customer.get('aid')}}`}>Usage</Link></div>
            <div>See Customer <Link to={`/invoices?base={"aid": ${customer.get('aid')}}`}>Invoices</Link> { this.renderExpectedInvoiceButton() }</div>
            { this.renderRebalanceButton() }
            { this.renderCreditCharge() }
          </div>
        }
      </div>
    );
  }
}

const mapStateToProps = (state, props) => ({
  currency: currencySelector(state, props),
  payment_gateways: paymentGatewaysSelector(state, props),
  cycles: state.list.get('cycles_list'),
  isExternalIdsAccepted: isExternalIdsAcceptedSelector(state, props),
});

export default withRouter(connect(mapStateToProps)(Customer));
