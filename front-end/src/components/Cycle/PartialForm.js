import React, { useState } from 'react';
import PropTypes from 'prop-types';
import Immutable from 'immutable';
import { Form, Col } from 'react-bootstrap';
import { ControlLabel, FormGroup, HelpBlock, Label } from '@/common/BootstrapCompat';
import Field from '@/components/Field';
import { parseIncludeExcludeIdsListValue } from '@/common/Util';
import moment from 'moment';

const PartialForm = ({
  item = Immutable.Map(),
  errors = Immutable.Map(),
  updateField,
  setError,
}) => {
  const [isPartial, togglePartial] = useState(false);
  const [isInclude, toggleInclude] = useState(true);
  const [includeDisplay, setInclude] = useState('');
  const [excludeDisplay, setExclude] = useState('');

  const includeError = null;
  const excludeError = null;

  const include = item.get('include', []);
  const exclude = item.get('exclude', []);
  const isRerun = item.get('isRerun', false);
  const isSchedule = item.get('isSchedule', false);
  const scheduleDate = moment(item.get('schedule', ''));
  const scheduleError = errors.get('schedule', null);

  const scheduleInputProps = {
    fieldType: 'datetime',
    isClearable: false,
    placeholder: 'Select Start Date...',
    minDate: moment(),
    style: { display: 'grid' },
  };

  const onTogglePartial = () => {
    togglePartial(!isPartial);
    if (isPartial) {
      updateField('include', []);
      setInclude('');
      updateField('include', []);
      setExclude('');
    } 
  }

  const onChangeSchedule = (newDate) => {
    if (moment.isMoment(newDate) && newDate.isValid()) {
      updateField('schedule', newDate.format());
      setError('schedule');
    } else {
      updateField('schedule', null);
    }
  };

  const onChangeInclude = (e) => {
    const value = e.target.value;
    setInclude(value);
    updateField('include', parseIncludeExcludeIdsListValue(value));
  };
  const onChangeExclude = (e) => {
    const value = e.target.value;
    setExclude(value);
    updateField('exclude', parseIncludeExcludeIdsListValue(value));
  };
  const onSetInclude = () => {
    toggleInclude(true);
    setExclude('');
    updateField('exclude', []);
  }
  const onSetExclude = () => {
    toggleInclude(false);
    setInclude('');
    updateField('include', []);
  }

  return (
    <Form className="form-horizontal">
      {isRerun && (
        <FormGroup className="mb0">
          <Col sm={3} as={ControlLabel}></Col>
          <Col sm={8}>
            <Label variant="danger">Cycle data will be reset (except for confirmed invoices)</Label>
          </Col>
        </FormGroup>
      )}
      {isSchedule && (
        <FormGroup validationState={scheduleError === null ? null : 'error'}>
          <Col sm={3} as={ControlLabel}></Col>
          <Col sm={8}>
            <Field
              fieldType="toggeledInput"
              value={scheduleDate.isValid() ? scheduleDate : null}
              onChange={onChangeSchedule}
              label="Schedule"
              inputProps={scheduleInputProps}
              disabledDisplayValue={null}
              suffix={moment.tz.guess()}
            />
            {scheduleError !== null && <HelpBlock>{scheduleError}</HelpBlock>}
          </Col>
        </FormGroup>
      )}
      <FormGroup>
        <Col sm={3} as={ControlLabel}></Col>
        <Col sm={8} className='mt10'>
          <Field fieldType="checkbox" value={isPartial} onChange={onTogglePartial} label={
            <span>Partial Cycle</span>
          } />
        </Col>
      </FormGroup>

      {isPartial && (
        <FormGroup validationState={includeError === null ? null : 'error'}>
          <Col sm={3} as={ControlLabel}></Col>
          <Col sm={8} className='mt10'>
            <Field fieldType="radio" onChange={onSetInclude} name="type" value="monetary" label="Include" checked={isInclude} className="inline" />
            <Field fieldType="radio" onChange={onSetExclude} name="type" value="monetary" label="Exclude" checked={!isInclude} className="inline ml10" />
          </Col>
        </FormGroup>
      )}
      {isPartial && isInclude && (
        <FormGroup validationState={excludeError === null ? null : 'error'}>
          <Col sm={3} as={ControlLabel}>
            Include Customer IDs
            <HelpBlock><small>Comma \ new line<br />separated numbers</small></HelpBlock>
          </Col>
          <Col sm={8}>
            <Field fieldType="textarea" onChange={onChangeInclude} value={includeDisplay} editable={isPartial} />
            {includeError !== null && <HelpBlock>{includeError}.</HelpBlock>}
            {include.length > 0 && (
              <Field fieldType="json" className="included-excluded-items" value={include} editable={false} />
            )}
          </Col>
        </FormGroup>
      )}
      {isPartial && !isInclude && (
        <FormGroup validationState={excludeError === null ? null : 'error'}>
          <Col sm={3} as={ControlLabel}>
            Exclude Customer IDs
            <HelpBlock><small>Comma \ new line<br />separated numbers</small></HelpBlock>
          </Col>
          <Col sm={8}>
            <Field fieldType="textarea" onChange={onChangeExclude} value={excludeDisplay}/>
            {excludeError !== null && <HelpBlock>{excludeError}.</HelpBlock>}
            {exclude.length > 0 && (
              <Field fieldType="json" className="included-excluded-items" value={exclude} editable={false} />
            )}
          </Col>
        </FormGroup>
      )}
    </Form>
  );
}

PartialForm.propTypes = {
  item: PropTypes.instanceOf(Immutable.Map),
  updateField: PropTypes.func,
  errors: PropTypes.instanceOf(Immutable.Map),
  setError: PropTypes.func,
};

export default PartialForm;
