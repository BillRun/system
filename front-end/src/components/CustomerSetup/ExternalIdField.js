import React from 'react';
import PropTypes from 'prop-types';
import { Col } from 'react-bootstrap';
import { ControlLabel, FormGroup, HelpBlock } from '@/common/BootstrapCompat';
import Field from '@/components/Field';

const isEmptyExternalId = value => value === '' || value === null || typeof value === 'undefined';

export const isValidExternalId = value => !isEmptyExternalId(value) && /^[1-9][0-9]*$/.test(`${value}`);

/**
 * Customer / Subscriber ID input on create, when external identifiers are accepted
 * (settings -> subscribers -> internal). Mandatory - the ID is not generated.
 */
const ExternalIdField = ({ label, value, onChange }) => {
  const empty = isEmptyExternalId(value);
  const valid = isValidExternalId(value);
  const onChangeValue = (e) => {
    const { value: newValue } = e.target;
    // number field already converts numeric input to a number
    onChange(newValue === '' ? undefined : newValue);
  };
  return (
    <FormGroup validationState={valid || empty ? null : 'error'}>
      <Col as={ControlLabel} sm={3} lg={2}>{label}<span className="danger-red"> *</span></Col>
      <Col sm={8} lg={9}>
        <Field fieldType="number" value={typeof value === 'undefined' || value === null ? '' : value} onChange={onChangeValue} />
        { valid || empty
          ? <HelpBlock className="mb0"><small>A unique positive integer</small></HelpBlock>
          : <HelpBlock className="mb0"><small>{label} must be a positive integer</small></HelpBlock>
        }
      </Col>
    </FormGroup>
  );
};

ExternalIdField.propTypes = {
  label: PropTypes.string.isRequired,
  value: PropTypes.oneOfType([PropTypes.string, PropTypes.number]),
  onChange: PropTypes.func.isRequired,
};

ExternalIdField.defaultProps = {
  value: undefined,
};

export default ExternalIdField;
