import Immutable from 'immutable';
import moment from 'moment';
import isNumber from 'is-number';
import removePrefix from 'remove-prefix';
import removeSuffix from 'remove-suffix';
import { titleCase, sentenceCase } from 'change-case';
import systemConfig from '../config/system';
import fieldNamesConfig from '../language/fieldNames.json';
import reportConfig from '../config/report';
import systemItemsConfig from '../config/entities.json';
import mainMenu from '../config/mainMenu.json';
import eventsConfig from '../config/events.json';
import ratesConfig from '../config/rates.json';
import importConfig from '../config/import.json';
import exportConfig from '../config/export.json';
import collectionsConfig from '../config/collections.json';
import customFieldsConfig from '../config/customFields.json';
import inputProcessorConfig from '../config/InputProcessor.json';
import discountConfig from '../config/discount.json';
import conditionsConfig from '../config/conditions.json';
import exportGeneratorConfig from '../config/exportGenerator.json';


/**
 * Get data from config files
 * @param  {[String/Array of strings]} key/path in config
 * @param  {[Any]} [defaultValue=null] If key/Path not exist
 * @return {[Any]} Value from config or default value if key/path not exist
 */

let configCache = Immutable.Map();

export const getConfig = (key, defaultValue = null) => {
  const path = Array.isArray(key) ? key : [key];
  if (configCache.isEmpty()) {
    configCache = Immutable.fromJS(systemConfig);
  }

  if (!configCache.has(path[0])) {
    switch (path[0]) {
      case 'env': {
        const env = Immutable.Map().withMutations((envWithMutations) => {
          Object.entries(process.env).forEach((value) => {
            if (value[0].startsWith('REACT_APP_')) {
              const envKey = value[0].replace("REACT_APP_", "");
              let envValue = value[1];
              if (envKey === 'serverApiUrl') {
                envValue = envValue.replace(/\/+$/, '');
              }
              if (value[1] === 'true') {
                envValue = true;
              } else if(value[1] === 'false') {
                envValue = false;
              } else if (isNumber(envValue)) {
                envValue = parseFloat(envValue);
              }
              envWithMutations.set(envKey, envValue);
            }
          });
        });
        configCache = configCache.set('env', env);
      }
        break;
      case 'reports': configCache = configCache.set('reports', Immutable.fromJS(reportConfig));
        break;
      case 'fieldNames': configCache = configCache.set('fieldNames', Immutable.fromJS(fieldNamesConfig));
        break;
      case 'systemItems': configCache = configCache.set('systemItems', Immutable.fromJS(systemItemsConfig));
        break;
      case 'mainMenu': configCache = configCache.set('mainMenu', Immutable.fromJS(mainMenu));
        break;
      case 'events': configCache = configCache.set('events', Immutable.fromJS(eventsConfig));
        break;
      case 'rates': configCache = configCache.set('rates', Immutable.fromJS(ratesConfig));
        break;
      case 'import': configCache = configCache.set('import', Immutable.fromJS(importConfig));
        break;
      case 'export': configCache = configCache.set('export', Immutable.fromJS(exportConfig));
        break;
      case 'collections': configCache = configCache.set('collections', Immutable.fromJS(collectionsConfig));
        break;
      case 'customFields': configCache = configCache.set('customFields', Immutable.fromJS(customFieldsConfig));
        break;
      case 'inputProcessor': configCache = configCache.set('inputProcessor', Immutable.fromJS(inputProcessorConfig));
        break;
      case 'discount': configCache = configCache.set('discount', Immutable.fromJS(discountConfig));
        break;
      case 'exportGenerator': configCache = configCache.set('exportGenerator', Immutable.fromJS(exportGeneratorConfig));
        break;
      case 'conditions': configCache = configCache.set('conditions', Immutable.fromJS(conditionsConfig));
        break;
      default: console.log(`Config category not exists ${path}`);
    }
  }
  return configCache.getIn(path, defaultValue);
};

export const replaceReplacements = (str, replacements = null, defaultValue = '') => {
  if (replacements === null) {
    replacements = {}; // force replace placeholders by empty string by default
  }
  return str.replace(/\{\{(\w+)\}\}/g, (match, key) => {
    return replacements[key] !== undefined ? replacements[key] : defaultValue;
  });
};

export const getFieldName = (field, category, defaultValue = null, replacements = null, defaultReplacementValue = '') => {
  const categoryName = getConfig(['fieldNames', category, field], false);
  if (typeof categoryName === 'string' && categoryName.length > 0) {
    return replaceReplacements(categoryName, replacements, defaultReplacementValue);
  }
  const rootName = getConfig(['fieldNames', field], false);
  if (typeof rootName === 'string' && rootName.length > 0) {
    return replaceReplacements(rootName, replacements, defaultReplacementValue);
  }
  if (defaultValue !== null) {
    return replaceReplacements(defaultValue, replacements, defaultReplacementValue);
  }
  return replaceReplacements(field, replacements, defaultReplacementValue);
};


export const getFieldNameType = (type) => {
  switch (type.toLocaleLowerCase()) {
    case 'account':
    case 'accounts':
    case 'customer':
      return 'account';
    case 'subscription':
    case 'subscriptions':
    case 'subscribers':
    case 'subscriber':
      return 'subscription';
    case 'lines':
    case 'line':
    case 'usage':
      return 'lines';
    case 'service':
    case 'services':
      return 'service';
    case 'plan':
    case 'plans':
      return 'plan';
    case 'rate':
    case 'rates':
    case 'product':
    case 'products':
      return 'product';
    default:
      return type;
  }
};

/*  Map entity different names to entities.json names */
export const getFieldEntityKey = (type) => {
  switch (type.toLocaleLowerCase()) {
    case 'account':
    case 'accounts':
    case 'customer':
      return 'customer';
    case 'lines':
    case 'line':
    case 'usage':
      return 'usage';
    default:
      return getFieldNameType(type);
  }
};

export const getZiroTimeDate = (date = moment()) => {
  const dateWithoutTime = moment(date).utcOffset(0);
  dateWithoutTime.set({ hour: 0, minute: 0, second: 0, millisecond: 0 });
  return dateWithoutTime;
};

export const getFirstName = item => item.get('first_name', item.get('firstname', ''));

export const getLastName = item => item.get('last_name', item.get('lastname', ''));

export const getCustomerId = item => item.get('aid', '');

export const getSubscriberId = item => item.get('sid', '');

export const buildPageTitle = (mode, entityName, item = Immutable.Map()) => {
  switch (mode) {
    case 'clone':
    case 'create': {
      const entitySettings = getConfig(['systemItems', entityName]);
      if (entitySettings) {
        return `Create New ${titleCase(entitySettings.get('itemName', entitySettings.get('itemType', '')))}`;
      }
      return 'Create';
    }

    case 'loading':
    case 'closeandnew': {
      const entitySettings = getConfig(['systemItems', entityName]);
      if (entitySettings) {
        if (entityName === 'customer') {
          return `Edit ${titleCase(entitySettings.get('itemName', entitySettings.get('itemType', '')))} - ${getFirstName(item)} ${getLastName(item)} [${getCustomerId(item)}]`;
        }
        if (entityName === 'subscription') {
          return `Edit ${titleCase(entitySettings.get('itemName', entitySettings.get('itemType', '')))} - ${getFirstName(item)} ${getLastName(item)} [${getSubscriberId(item)}]`;
        }
        if (entityName === 'auto_renew') {
          return `Edit ${titleCase(entitySettings.get('itemName', entitySettings.get('itemType', '')))}`;
        }
        return `Edit ${titleCase(entitySettings.get('itemName', entitySettings.get('itemType', '')))} - ${item.get(entitySettings.get('uniqueField', ''), '')}`;
      }
      return 'Edit';
    }

    case 'view': {
      const entitySettings = getConfig(['systemItems', entityName]);
      if (entitySettings) {
        if (entityName === 'customer') {
          return `${titleCase(entitySettings.get('itemName', entitySettings.get('itemType', '')))} - ${getFirstName(item)} ${getLastName(item)} [${getCustomerId(item)}]`;
        }
        if (entityName === 'subscription') {
          return `${titleCase(entitySettings.get('itemName', entitySettings.get('itemType', '')))} - ${getFirstName(item)} ${getLastName(item)} [${getSubscriberId(item)}]`;
        }
        return `${titleCase(entitySettings.get('itemName', entitySettings.get('itemType', '')))} - ${item.get(entitySettings.get('uniqueField', ''), '')}`;
      }
      return 'View';
    }

    case 'update': {
      const entitySettings = getConfig(['systemItems', entityName]);
      if (entitySettings) {
        if (entityName === 'customer') {
          return `Update ${titleCase(entitySettings.get('itemName', entitySettings.get('itemType', '')))} - ${getFirstName(item)} ${getLastName(item)} [${getCustomerId(item)}]`;
        }
        if (entityName === 'subscription') {
          return `Update ${titleCase(entitySettings.get('itemName', entitySettings.get('itemType', '')))} - ${getFirstName(item)} ${getLastName(item)} [${getSubscriberId(item)}]`;
        }
        return `Update ${titleCase(entitySettings.get('itemName', entitySettings.get('itemType', '')))} - ${item.get(entitySettings.get('uniqueField', ''), '')}`;
      }
      return 'Update';
    }
    default:
      return '';
  }
};

export const getItemDateValue = (item, fieldName, defaultValue = moment()) => {
  const fieldPath = toImmutableList(fieldName).toArray();
  if (Immutable.Map.isMap(item)) {
    const dateString = item.getIn(fieldPath, false);
    if (typeof dateString === 'string') {
      const dateFromString = moment(dateString);
      if (dateFromString.isValid()) {
        return dateFromString;
      }
    }
    const dateUnix = item.getIn([...fieldPath, 'sec'], false);
    if (typeof dateUnix === 'number') {
      const dateFromTimestemp = moment.unix(dateUnix);
      if (dateFromTimestemp.isValid()) {
        return dateFromTimestemp;
      }
    }
  }
  return defaultValue;
};

export const getItemId = (item, defaultValue = null) => {
  if (Immutable.Map.isMap(item)) {
    return item.getIn(['_id', '$id'], defaultValue);
  }
  return defaultValue;
};

export const isItemClosed = (item) => {
  const earlyExpiration = item.getIn(['revision_info', 'early_expiration'], null);
  if (earlyExpiration !== null) {
    return earlyExpiration;
  }
  const toTime = getItemDateValue(item, 'to');
  return toTime.isAfter(moment()) && toTime.isBefore(moment().add(50, 'years'));
};

export const isItemReopened = (item, prevItem) => {
  const currentFrom = getItemDateValue(item, 'from', false);
  const prevTo = getItemDateValue(prevItem, 'to', false);
  if (!currentFrom || !prevTo) {
    return false;
  }

  return currentFrom.isAfter(prevTo.add(1, 'days'));
};

export const isItemFinite = (item, toField = 'to') => {
  const toTime = getItemDateValue(item, toField);
  return toTime.isBefore(moment().add(50, 'years'));
};

export const getItemMode = (item, undefinedItemStatus = 'create') => {
  if (Immutable.Map.isMap(item)) {
    if (getItemId(item, null) === null) {
      return 'create';
    }
    const status = item.getIn(['revision_info', 'status'], '');
    const isLast = item.getIn(['revision_info', 'is_last'], true);
    if (['expired'].includes(status) || (status === 'active' && !isLast)) {
      return 'view';
    }
    if (['future'].includes(status) || isItemClosed(item)) {
      return 'update';
    }
    return 'closeandnew';
  }
  return undefinedItemStatus;
};

export const getItemMinFromDate = (item, minDate) => {
  // item and minDate
  if (minDate && getItemId(item, false)) {
    return moment.max(minDate, getItemDateValue(item, 'originalValue', getItemDateValue(item, 'from', moment(0))));
  }
  // only item
  if(getItemId(item, false)) {
    return getItemDateValue(item, 'originalValue', getItemDateValue(item, 'from', moment(0)));
  }
  // only minDate
  if (minDate) {
    return minDate;
  }
  // allow component set default value if no item and minDate exist
  return undefined;
};

export const getRevisionStartIndex = (item, revisions) => {
  const index = revisions.findIndex(revision => getItemId(revision) === getItemId(item));
  if (index <= 0) {
    return 0;
  }
  if (index + 1 === revisions.size) {
    return ((index - 2) >= 0) ? index - 2 : 0;
  }
  return index - 1;
};

export const formatSelectOptions = option => (
  Immutable.Map.isMap(option)
    ? ({ value: option.get('value', ''), label: option.get('label', '') })
    : ({ value: option, label: sentenceCase(option) })
);

export const parseConfigSelectOptions = configOption => formatSelectOptions(
  configOption.has('title')
    ? Immutable.Map({ value: configOption.get('id'), label: configOption.get('title') })
    : configOption.get('id')
);

export const parseFieldSelectOptions = (fieldOption) => formatSelectOptions(
  Immutable.Map({
    value: fieldOption.get('field_name'),
    label: fieldOption.get('title', fieldOption.get('field_name'), ''),
  })
);

export const isLinkerField = (field = Immutable.Map()) => (
  field.get('unique', false) &&
  !field.get('generated', false) &&
  field.get('editable', true)
);

export const isUpdaterField = (field = Immutable.Map()) => (
  field.get('unique', false) ||
  (field.get('field_name','') === 'key' && field.get('mandatory', false) && field.get('system', false)) ||
  (field.get('field_name','') === 'name' && field.get('mandatory', false) && field.get('system', false))
);

export const createReportColumnLabel = (label, fieldsOptions, opOptions, oldField, oldOp, newField, newOp) => {
  const oldFieldLabel = oldField === '' ? '' : fieldsOptions.find(
    fieldConfig => fieldConfig.get('id') === oldField, null, Immutable.Map({ title: newField }),
  ).get('title', '');
  const newFieldLabel = oldField === newField ? oldFieldLabel : fieldsOptions.find(
    fieldConfig => fieldConfig.get('id') === newField, null, Immutable.Map({ title: newField }),
  ).get('title', '');

  const oldOpLabel = oldOp === '' ? '' : opOptions.find(
    groupByOperator => groupByOperator.get('id') === oldOp, null, Immutable.Map(),
  ).get('title', '');
  const newOpLabel = oldOp === newOp ? oldOpLabel : opOptions.find(
    groupByOperator => groupByOperator.get('id') === newOp, null, Immutable.Map(),
  ).get('title', '');
  // Check if label is empty or was NOT changed by user
  const oldLabel = oldOpLabel === '' || oldOp === 'group' ? oldFieldLabel : `${oldFieldLabel} (${oldOpLabel})`;
  if (label === '' || label === oldLabel) {
    return newOpLabel === '' || newOp === 'group' ? newFieldLabel : `${newFieldLabel} (${newOpLabel})`;
  }
  return label;
};

export const getSettingsKey = (entityName, asArray = false) => {
  const key = getConfig(['systemItems', getFieldEntityKey(entityName), 'settingsKey'], entityName);
  if (asArray) {
    return key.split('.');
  }
  return key;

};

export const getSettingsPath = (entityName, asArray = false, extraPath = []) => {
  const key = getSettingsKey(entityName, true);
  const path = (extraPath.length > 0) ? [...key, ...extraPath] : key;
  if (asArray) {
    return path;
  }
  return path.join('.');
};

export const getRateByKey = (rates, rateKey) => rates.find(rate => rate.get('key', '') === rateKey) || Immutable.Map();

export const getRateUsaget = rate => rate.get('rates', Immutable.Map()).keySeq().first() || '';

export const getRateUsagetByKey = (rates, rateKey) => getRateUsaget(getRateByKey(rates, rateKey));

export const getRateUnit = (rate, usaget) => rate.getIn(['rates', usaget, 'BASE', 'rate', 0, 'uom_display', 'range'], '');

export const getUom = (propertyTypes, usageTypes, usaget) => {
  const selectedUsaget = usageTypes.find(usageType => usageType.get('usage_type', '') === usaget) || Immutable.Map();
  return (propertyTypes.find(prop => prop.get('type', '') === selectedUsaget.get('property_type', '')) || Immutable.Map()).get('uom', Immutable.List());
};

export const getUsagePropertyType = (usageTypesData, usage) =>
  (usageTypesData.find(usaget => usaget.get('usage_type', '') === usage) || Immutable.Map()).get('property_type', '');

export const getUnitLabel = (propertyTypes, usageTypes, usaget, unit) => {
  const uom = getUom(propertyTypes, usageTypes, usaget);
  return (uom.find(propertyType => propertyType.get('name', '') === unit) || Immutable.Map()).get('label', '');
};

export const getValueByUnit = (propertyTypes, usageTypes, usaget, unit, value, toBaseUnit = true) => { // eslint-disable-line max-len
  if (value === 'UNLIMITED') {
    return 'UNLIMITED';
  }
  const uom = getUom(propertyTypes, usageTypes, usaget);
  const u = (uom.find(propertyType => propertyType.get('name', '') === unit) || Immutable.Map()).get('unit', 1);
  return (value.toString().split(',').map(val => (toBaseUnit ? (val * u) : (val / u))).join());
};

const getItemConvertedRates = (propertyTypes, usageTypes, item, toBaseUnit, type) => {
  const convertedRates = item.get('rates', Immutable.Map()).withMutations((ratesWithMutations) => {
    ratesWithMutations.forEach((rates, usagetOrPlan) => {
      rates.forEach((rate, planOrUsaget) => {
        const usaget = (type === 'product' ? usagetOrPlan : planOrUsaget);
        const plan = (type === 'product' ? planOrUsaget : usagetOrPlan);
        rate.get('rate', Immutable.List()).forEach((rateStep, index) => {
          const rangeUnit = rateStep.getIn(['uom_display', 'range'], 'counter');
          const intervalUnit = rateStep.getIn(['uom_display', 'interval'], 'counter');
          const convertedFrom = getValueByUnit(propertyTypes, usageTypes, usaget, rangeUnit, rateStep.get('from'), toBaseUnit);
          const newFrom = isNumber(convertedFrom) ? parseFloat(convertedFrom) : convertedFrom;
          const to = rateStep.get('to');
          const convertedTo = (to === 'UNLIMITED' ? 'UNLIMITED' : getValueByUnit(propertyTypes, usageTypes, usaget, rangeUnit, to, toBaseUnit));
          const newTo = isNumber(convertedTo) ? parseFloat(convertedTo) : convertedTo;
          const price = rateStep.get('price');
          const convertedPrice = isNumber(price) ? parseFloat(price) : price;
          const convertedInterval = getValueByUnit(propertyTypes, usageTypes, usaget, intervalUnit, rateStep.get('interval'), toBaseUnit);
          const newInterval = isNumber(convertedInterval) ? parseFloat(convertedInterval) : convertedInterval;
          const ratePath = (type === 'product' ? [usaget, plan, 'rate', index] : [plan, usaget, 'rate', index]);
          ratesWithMutations.setIn([...ratePath, 'from'], newFrom);
          ratesWithMutations.setIn([...ratePath, 'to'], newTo);
          ratesWithMutations.setIn([...ratePath, 'price'], convertedPrice);
          ratesWithMutations.setIn([...ratePath, 'interval'], newInterval);
        });
        const percentage = rate.get('percentage', null);
        if (percentage !== null) {
          const ratePath = (type === 'product' ? [usaget, plan] : [plan, usaget]);
          const convertedPercentage = toBaseUnit ? percentage / 100 : percentage * 100;
          ratesWithMutations.setIn([...ratePath, 'percentage'], convertedPercentage);
        }
      });
    });
  });
  return !convertedRates.isEmpty()
    ? convertedRates
    : Immutable.Map();
};

export const getProductConvertedRates = (propertyTypes, usageTypes, item, toBaseUnit = true) => getItemConvertedRates(propertyTypes, usageTypes, item, toBaseUnit, 'product');

export const getPlanConvertedRates = (propertyTypes, usageTypes, item, toBaseUnit = true) => getItemConvertedRates(propertyTypes, usageTypes, item, toBaseUnit, 'plan');

export const getPlanConvertedPpThresholds = (propertyTypes, usageTypes, ppIncludes, item, toBaseUnit = true) => { // eslint-disable-line max-len
  const convertedPpThresholds = item.get('pp_threshold', Immutable.Map()).withMutations((ppThresholdsWithMutations) => {
    ppThresholdsWithMutations.forEach((value, ppId) => {
      const ppInclude = ppIncludes.find(pp => pp.get('external_id', '') === parseInt(ppId)) || Immutable.Map();
      const unit = ppInclude.get('charging_by_usaget_unit', false);
      if (unit) {
        const usaget = ppInclude.get('charging_by_usaget', '');
        const newValue = getValueByUnit(propertyTypes, usageTypes, usaget, unit, value, toBaseUnit);
        ppThresholdsWithMutations.set(ppId, parseFloat(newValue));
      }
    });
  });
  return !convertedPpThresholds.isEmpty()
    ? convertedPpThresholds
    : Immutable.Map();
};

export const getPlanConvertedNotificationThresholds = (propertyTypes, usageTypes, ppIncludes, item, toBaseUnit = true) => { // eslint-disable-line max-len
  const convertedPpThresholds = item.get('notifications_threshold', Immutable.Map()).withMutations((notificationThresholdsWithMutations) => {
    notificationThresholdsWithMutations.forEach((notifications, ppId) => {
      const ppInclude = ppIncludes.find(pp => pp.get('external_id', '') === parseInt(ppId)) || Immutable.Map();
      const unit = ppInclude.get('charging_by_usaget_unit', false);
      if (unit) {
        const usaget = ppInclude.get('charging_by_usaget', '');
        notifications.forEach((notification, index) => {
          const value = notification.get('value', '');
          const newValue = getValueByUnit(propertyTypes, usageTypes, usaget, unit, value, toBaseUnit); // eslint-disable-line max-len
          notificationThresholdsWithMutations.setIn([ppId, index, 'value'], parseFloat(newValue));
        });
      }
    });
  });
  return !convertedPpThresholds.isEmpty()
    ? convertedPpThresholds
    : Immutable.Map();
};

export const getPlanConvertedPpIncludes = (propertyTypes, usageTypes, ppIncludes, item, toBaseUnit = true) => { // eslint-disable-line max-len
  const convertedIncludes = item.get('include', Immutable.Map()).withMutations((includesWithMutations) => {
    includesWithMutations.forEach((include, index) => {
      const ppId = include.get('pp_includes_external_id', '');
      const ppInclude = ppIncludes.find(pp => pp.get('external_id', '') === parseInt(ppId)) || Immutable.Map();
      const unit = ppInclude.get('charging_by_usaget_unit', false);
      if (unit) {
        const usaget = ppInclude.get('charging_by_usaget', '');
        const value = include.get('usagev');
        const newValue = getValueByUnit(propertyTypes, usageTypes, usaget, unit, value, toBaseUnit);
        includesWithMutations.setIn([index, 'usagev'], parseFloat(newValue));
      }
    });
  });
  return !convertedIncludes.isEmpty()
    ? convertedIncludes
    : Immutable.Map();
};

export const getGroupUsaget = group => (group.get('cost', false) !== false
  ? 'cost'
  : group.get('usage_types', Immutable.Map()).keySeq().get(0, false));

export const getGroupUsageTypes = group => (group.get('cost', false) !== false
  ? 'cost'
  : Immutable.List(group.get('usage_types', Immutable.Map()).keySeq().toArray()));

export const isGroupMonetaryBased = group => getGroupUsaget(group) === 'cost';

export const getGroupValue = group => (isGroupMonetaryBased(group)
  ? group.get('cost', '')
  : group.get('value', ''));

export const getGroupUsages = group => (isGroupMonetaryBased(group)
  ? Immutable.List(['cost'])
  : Immutable.List(group.get('usage_types', Immutable.Map()).keySeq().toArray()));

export const getGroupUnit = group => (isGroupMonetaryBased(group)
  ? 'cost'
  : group.get('usage_types', Immutable.Map()).valueSeq().get(0, Immutable.Map()).get('unit', false));

export const getUomByPropertyType = (propertyTypes, propertyType) =>
  (propertyTypes.find(prop => prop.get('type', '') === propertyType) || Immutable.Map()).get('uom', Immutable.List());

export const getUnitLabelByPropertyType = (propertyTypes, propertyType, unit) =>
  (getUomByPropertyType(propertyTypes, propertyType)
    .find(uom => uom.get('name', '') === unit) || Immutable.Map()).get('label', unit);

/**
 * Convert the include.products_groups references of a service fetched from the API
 * into the include.groups shape the Events / Reports screens consume.
 * The products of the group and its activity types are taken from the referenced
 * products group, keyed by its key.
 * There is no backward compatibility to the old include.groups structure - of the
 * groups stored there only the service counters, which were not moved to products
 * groups, are kept.
 * Operates on the plain (not immutable) service object.
 */
export const mergeServiceProductsGroupsIncludes = (service, productsGroupsByKey) => {
  const include = service.include || {};
  const entries = Array.isArray(include.products_groups) ? include.products_groups : [];
  const oldGroups = (include.groups && !Array.isArray(include.groups)) ? include.groups : {};
  const groups = {};
  Object.keys(oldGroups).forEach((groupName) => {
    if (oldGroups[groupName] && oldGroups[groupName].counter_only) {
      groups[groupName] = oldGroups[groupName];
    }
  });
  entries.forEach((entry) => {
    if (!entry || !entry.key) {
      return;
    }
    const productsGroup = productsGroupsByKey[entry.key] || {};
    const group = {
      account_shared: entry.account_shared || false,
      account_pool: entry.account_pool || false,
      quantity_affected: entry.quantity_affected || false,
      rates: productsGroup.rates || [],
    };
    if (Object.prototype.hasOwnProperty.call(entry, 'cost')) {
      group.cost = entry.cost;
    } else {
      group.value = entry.value;
      group.unit = entry.unit;
      group.usage_types = {};
      (productsGroup.usage_types || []).forEach((usageType) => {
        group.usage_types[usageType] = { unit: entry.unit };
      });
    }
    groups[entry.key] = group;
  });
  return Object.assign({}, service, {
    include: Object.assign({}, include, { groups }),
  });
};

/**
 * Collect the group names already taken in the balance groups namespace from the
 * getAllGroupsQuery responses: the include.groups names of plans and services (the
 * service counters), the include.products_groups keys of services and the products
 * groups keys. A products group key becomes a balance group name exactly like a
 * counter name does, so a counter cannot be named after a products group.
 * Operates on the plain (not immutable) API responses, returns a plain array of unique names.
 */
export const collectExistingGroupNames = (responses = []) => {
  const names = new Set();
  responses.forEach((response) => {
    const details = (response && response.data && Array.isArray(response.data.details))
      ? response.data.details
      : [];
    details.forEach((item) => {
      if (!item) {
        return;
      }
      if (typeof item.key === 'string' && item.key !== '') { // a products group
        names.add(item.key);
      }
      const include = item.include || {};
      if (include.groups && !Array.isArray(include.groups)) {
        Object.keys(include.groups).forEach(name => names.add(name));
      }
      if (Array.isArray(include.products_groups)) {
        include.products_groups.forEach((entry) => {
          if (entry && typeof entry.key === 'string' && entry.key !== '') {
            names.add(entry.key);
          }
        });
      }
    });
  });
  return [...names];
};

/**
 * The products groups a service revision can include, resolved the way the backend
 * validates them: a group is available when one of its revisions overlaps the service
 * revision dates. Of the overlapping revisions the one in effect at the service start
 * is returned, else the earliest, so the screen shows the products the service starts with.
 * @param {Immutable.List} revisions every revision of every products group, from / to as date strings
 * @param {moment} serviceFrom the service revision start
 * @param {moment|null} serviceTo the service revision end, null for unlimited
 * @return {Immutable.List} one revision per available products group key
 */
export const getProductsGroupsForRevision = (revisions, serviceFrom, serviceTo = null) => revisions
  .filter((revision) => {
    const from = getItemDateValue(revision, 'from', moment(0));
    const startsBeforeEnd = serviceTo === null || from.isBefore(serviceTo);
    const endsAfterStart = !revision.has('to') || getItemDateValue(revision, 'to').isAfter(serviceFrom);
    return startsBeforeEnd && endsAfterStart;
  })
  .groupBy(revision => revision.get('key', ''))
  .map((groupRevisions) => {
    const sorted = groupRevisions.sortBy(revision => getItemDateValue(revision, 'from', moment(0)).valueOf());
    return sorted.findLast(revision => !getItemDateValue(revision, 'from', moment(0)).isAfter(serviceFrom)) || sorted.first();
  })
  .toList();

/**
 * The latest revision of every products group, to still show the details of a group
 * that a service includes although none of its revisions overlaps the service revision.
 * @param {Immutable.List} revisions every revision of every products group
 * @return {Immutable.List} one revision per products group key
 */
export const getProductsGroupsLatestRevisions = revisions => revisions
  .groupBy(revision => revision.get('key', ''))
  .map(groupRevisions => groupRevisions.maxBy(revision => getItemDateValue(revision, 'from', moment(0)).valueOf()))
  .toList();

/**
 * the unit of measure data of a unit name, looked up across all property types.
 * unit names are unique across the property types, and for an include entry the
 * backend validates the unit against the products group property type.
 */
export const getUomDataByUnitName = (propertyTypes, unit) => propertyTypes
  .map(propertyType => propertyType.get('uom', Immutable.List()).find(uom => uom.get('name', '') === unit))
  .find(uom => uom !== undefined) || Immutable.Map();

/**
 * include values are stored in the property type base unit and displayed in the
 * chosen unit: values are converted to the base unit on save (toBaseUnit) and
 * back to the chosen unit on load - include.groups and include.products_groups alike.
 */
export const getPlanConvertedIncludes = (propertyTypes, usageTypes, item, toBaseUnit = true) => {
  const convertedIncludes = item.get('include', Immutable.Map()).withMutations((includesWithMutations) => {
    includesWithMutations.get('groups', Immutable.Map()).forEach((include, group) => {
      const unit = getGroupUnit(include);
      const usaget = getGroupUsaget(include);
      if (unit && usaget && !isGroupMonetaryBased(include)) {
        const value = getGroupValue(include);
        const newValue = getValueByUnit(propertyTypes, usageTypes, usaget, unit, value, toBaseUnit);
        const newConvertedValue = (newValue === 'UNLIMITED') ? newValue : parseFloat(newValue);
        includesWithMutations.setIn(['groups', group, 'value'], newConvertedValue);
      }
    });
    includesWithMutations.get('products_groups', Immutable.List()).forEach((productsGroup, index) => {
      const unit = productsGroup.get('unit', '');
      const value = productsGroup.get('value', '');
      // monetary based entries carry no unit, and UNLIMITED has no magnitude to convert
      const factor = getUomDataByUnitName(propertyTypes, unit).get('unit', false);
      if (unit === '' || value === '' || value === 'UNLIMITED' || factor === false) {
        return;
      }
      includesWithMutations.setIn(['products_groups', index, 'value'], toBaseUnit ? value * factor : value / factor);
    });
  });
  return !convertedIncludes.isEmpty()
    ? convertedIncludes
    : Immutable.Map();
};

export const convertServiceBalancePeriodToObject = (item) => {
  if (['', 'default'].includes(item.get('balance_period', 'default'))) {
    return { type: 'default', unit: '', value: '' };
  }
  const balancePeriodArray = item.get('balance_period', '').split(' ');
  const unit = balancePeriodArray[balancePeriodArray.length - 1];
  const value = Number(balancePeriodArray[balancePeriodArray.length - 2]);
  const type = 'custom_period';
  return { type, unit, value: (unit === 'days') ? value + 1 : value };
};

export const convertServiceBalancePeriodToString = (item) => {
  if (['', 'default'].includes(item.getIn(['balance_period', 'type'], 'default'))) {
    return 'default';
  }
  const unit = item.getIn(['balance_period', 'unit'], '');
  const value = item.getIn(['balance_period', 'value'], 1);
  const balancePeriod = (unit === 'days') ? `tomorrow +${value - 1} days` : `+${value} ${unit}`;
  return balancePeriod;
};

export const getAvailableFields = (settings, additionalFields = []) => {
  const fields = settings
    .get('fields', Immutable.List())
    .map(field => (Immutable.Map({ value: field, label: field })))
    .sortBy(field => field.get('value', ''));
  const computedFields = settings
    .getIn(['processor', 'calculated_fields'], Immutable.List())
    .map(field => field.get('target_field', ''))
    .map(field => (Immutable.Map({ value: field, label: `${field} (Computed)`})))
    .sortBy(field => field.get('value', ''));
  return Immutable.List([...fields, ...computedFields, ...Immutable.fromJS(additionalFields)])
};

export const escapeRegExp = text =>
  text.toString().replace(/[-[\]{}()*+?.,\\^$|#\s]/g, '\\$&');

export const createRateListNameByArgs = (query = Immutable.Map()) => query.reduce((acc, value, key) => `${acc}.${key}.${value}`, 'rates');

export const setFieldTitle = (field, entity, keyProperty = 'field_name') => {
  if (field.has('title')) {
    return field;
  }
  const entityName = getFieldNameType(!entity && field.has('entity') ? field.get('entity') : entity);
  const key = field.get(keyProperty, '');
  const defaultLabel = sentenceCase(field.get(keyProperty, ''));
  return field.set('title', getFieldName(key, entityName, defaultLabel));
};

export const addPlayToFieldTitle = (field, plays = Immutable.Map()) => {
  const fieldPlays = field.get('plays', Immutable.List());
  if (!fieldPlays.isEmpty()) {
    const fieldPlayLabels = fieldPlays.reduce(
      (result, playName) => result.push(plays.get(playName, playName)),
      Immutable.List(),
    ).join(', ');
    return field.set('title', `${field.get('title', '')} (${fieldPlayLabels})`);
  }
  return field;
};

export const toImmutableList = (value) => {
  if ([undefined, null, ''].includes(value)) {
    return Immutable.List();
  }
  if (Array.isArray(value)) {
    return Immutable.List([...value]);
  }
  if (Immutable.Iterable.isIterable(value)) {
    return value.toList();
  }
  return Immutable.List([value]);
};

export const sortFieldOption = (optionsA, optionB) => {
  const a = optionsA.get('title', '').toUpperCase(); // ignore upper and lowercase
  const b = optionB.get('title', '').toUpperCase(); // ignore upper and lowercase
  if (a < b) {
    return -1;
  }
  if (a > b) {
    return 1;
  }
  return 0;
};

export const inConfigOptionBlackList = (config, value, configName = 'exclude') => {
  const blackList = config.get(configName, Immutable.List());
  if (blackList.isEmpty()) {
    return false;
  }
  return blackList.includes(value);
};

export const inConfigOptionWhiteList = (config, value, configName = 'include') => {
  const whiteList = config.get(configName, Immutable.List());
  if (whiteList.isEmpty()) {
    return true;
  }
  return whiteList.includes(value);
};

export const onlyLineForeignFields = lineField => lineField.has('foreign');

export const foreignFieldWithoutDates = foreignField => foreignField.getIn(['foreign', 'translate', 'type'], '') !== 'unixTimeToString';

export const isEditableFiledProperty = (field, editable, propName = '') => {
  if (!editable) {
    return false;
  }
  const changeableProps = field.get('changeable_props', null);
  if (changeableProps === null) {
    return !field.get('system', false);
  }
  if (propName === '') {
    return !changeableProps.isEmpty();
  }
  return changeableProps.includes(propName);
};

export const shouldUsePlays = availablePlays => (availablePlays.size > 1);

export const getPlayOptions = availablePlays => availablePlays.map(play => ({
  value: play.get('name', ''),
  label: play.get('label', play.get('name', '')),
})).toArray();

/**
 * return the property type of that matches a usage type/s
 * @param  {[List]} propertyTypes [List of property types]
 * @param  {[List]} usageTypes    [List of usage types]
 * @return {[Set]}               [Set of matching property types]
 */
export const inferPropTypeFromUsageType = (propertyTypes, usageTypes) => {
  const uom = Immutable.List().withMutations((listWithMutations) => {
    if (usageTypes && !usageTypes.isEmpty()) {
      usageTypes.forEach(usaget => listWithMutations.push(usaget.get('unit', '')));
    }
  });
  const props = Immutable.List().withMutations((listWithMutations) => {
    propertyTypes.forEach((p) => {
      const units = p.get('uom', Immutable.List()).reduce((acc, curr) =>
        acc.push(curr.get('name', '')), Immutable.List());
      const t = Immutable.Map({ type: p.get('type', ''), uom: units });
      listWithMutations.push(t);
    });
  });
  return Immutable.Set().withMutations((listWithMutations) => {
    props.forEach((prop) => {
      uom.forEach((unit) => {
        if (prop.get('uom', Immutable.List()).includes(unit)) {
          listWithMutations.add(prop.get('type', ''));
        }
      });
    });
  });
};



export const formatPluginLabel = (plugin) => {
  const plugin_key = 'Plugin';
  if (!Immutable.Map.isMap(plugin)) {
    return plugin_key;
  }
  const name = plugin.get('name', plugin_key);
  if (name === plugin_key) {
    return plugin_key;
  }
  return titleCase(name.substring(0, name.lastIndexOf(plugin_key)));
}

export const parsePeriodPhpFormat = (value) => {
  if (typeof value !== 'string' || value === '') {
    return { suffix: '', prefix: '', number: '' };
  }
  const suffixes = {
    minutes: 'minutes',
    minute: 'minutes',
    hours: 'hours',
    hour: 'hours',
    days: 'days',
    day: 'days',
    weeks: 'weeks',
    week: 'weeks',
    months: 'months',
    month: 'months',
    years: 'years',
    year: 'years',
  };
  const [valueWithoutPrefix, prefix] = removePrefix(value.toLocaleLowerCase(), ['+', '-', ' ']);
  const [valueWithoutPrefixAndSuffix, suffix] = removeSuffix(valueWithoutPrefix, Object.keys(suffixes));
  const number = isNumber(valueWithoutPrefixAndSuffix) ? Math.abs(parseFloat(valueWithoutPrefixAndSuffix)) : '';
  return { prefix, number, suffix: suffixes[suffix] || '' };
}

export const getSelectOptionsFromConfig = (configPath) => {
  return getConfig(configPath, Immutable.List())
    .map(parseConfigSelectOptions)
    .toArray();
}

export const getConditionFromConfig = (configPath) => {
  const enabledOperators = getConfig(configPath, Immutable.List());
  return getConditions(enabledOperators);
}

export const createReportSaveToBillsField = (field, prefix = '') => {
  let title = field.get('payment_gateway');
  title += `: ${getFieldName(field.get('field_name', ''), 'bills')}`;
  if (field.get('is_multi', false)) {
    title += ` (${field.getIn(['file_type'], '')})`;
  }
  title = title.trim();
  return Immutable.Map({
    field_name: `${prefix}.${field.get('field_name', '')}`,
    title,
    type: field.getIn(['type'], 'text'),
    payment_gateway: field.get('payment_gateway')
  });
}

export const getConditions = (enabledOperators = Immutable.List()) => {
  const availableOperators = getConfig(['conditions', 'operators'], Immutable.List());
  return Immutable.List().withMutations((opsWithMutations) => {
    enabledOperators.forEach((enabledOperator) => {
      const opConfig = availableOperators.find(op => op.get('id', '') === enabledOperator.get('id', ''), null, null);
      if (opConfig === null) {
        opsWithMutations.push(enabledOperator);
      } else {
        opsWithMutations.push(opConfig.merge(enabledOperator));
      }
    });
  });
}

export const convertToOldRecurrence = (item) => {
  return item.withMutations((itemWithMutations) => {
    const frequency = item.getIn(['recurrence', 'frequency'], '');
    if (itemWithMutations.hasIn(['recurrence', 'frequency']) && [1, 12].includes(frequency)) {
      if (frequency === 12) {
        itemWithMutations.setIn(['recurrence', 'periodicity'], 'year');
      } else {
        itemWithMutations.setIn(['recurrence', 'periodicity'], 'month');
      }
      itemWithMutations.deleteIn(['recurrence', 'frequency']);
      itemWithMutations.deleteIn(['recurrence', 'start']);
      itemWithMutations.deleteIn(['recurrence', 'converted']);
    }
  });
}

export const convertToNewRecurrence = (item) => {
  return item.withMutations((itemWithMutations) => {
    if (!itemWithMutations.hasIn(['recurrence', 'frequency'])) {
      let frequency = '';
      const periodicity = itemWithMutations.getIn(['recurrence', 'periodicity'], '');
      if (periodicity === 'month') {
        frequency = 1;
      } else if (periodicity === 'year') {
        frequency = 12;
      }
      itemWithMutations.setIn(['recurrence', 'start'], 1);
      itemWithMutations.setIn(['recurrence', 'frequency'], frequency);
      itemWithMutations.setIn(['recurrence', 'converted'], true);
      itemWithMutations.deleteIn(['recurrence', 'periodicity']);
    }
  });
}

export const reCalculateCycles = (prices, index, value, cycle_unlimited) => prices.reduce((newList, price, i) => {
  if (i === index) {
    // set new To
    if (typeof value === 'undefined') { // first item was removed
      price = price.set('to', parseInt(price.get('to', 0) || 0) - parseInt(price.get('from', 0) || 0));
    } else if (value === cycle_unlimited) { // last value set to unlimited
      price = price.set('to', value);
    } else { // simple case, update to new value
      price = price.set('to', parseInt(price.get('from') || 0) + parseInt(value));
    }
    // set new From
    if (index === 0) {
       price = price.set('from', 0);
    }
    return newList.push(price);
  } else if (i > index) {
    const from = price.get('from', 0);
    const to = price.get('to', '');
    // set new From
    const prevTo = parseInt(newList.last().get('to', 0) || 0);
    price = price.set('from', prevTo);
    // set new To
    if (to === '') { // TO not set
      price = price.set('to', price.get('from'));
    } else if (to === cycle_unlimited) { // TO is unlimited
      // do nothing
    } else { // normal case, update with shifting
      const diff = parseInt(to || 0) - parseInt(from || 0);
      price = price.set('to', prevTo + diff);
    }
    return newList.push(price);
  }
  return newList.push(price);
}, Immutable.List());

export const plansOrServicesToSelectOptions = items => items.map(item => ({
  value: item.get('name', ''),
  label: item.get('description', item.get('name', '')),
  isByCycles: item.get('balance_period', '') === '',
}));

export const isValueOn = val => {
  if (val === undefined || val === null) {
    return false;
  }
  if (isNumber(val)) {
    return parseFloat(val) > 0;
  }
  if (typeof val === 'boolean') {
    return val;
  }
  if (typeof val === 'string') {
    return ['yes', 'true', 'on', 'y'].includes(val.toLocaleLowerCase());
  }
  return false;
}

export const isEmptyString = value => (typeof value === 'string' || value instanceof String) && value.trim().length === 0;

export const isValidUrl = (value) => {
  try {
    new URL(value);
    return true;
  } catch (err) {
    return false;
  }
}

export const parseIncludeExcludeIdsListValue = (value) => value
  .trim()
  .split(/\r\n|\r|\n|,/)
  .map(v => v.trim())
  .filter(v => v.length)
  .map(v => isNumber(v) ? parseFloat(v) : v);

export const getChargeStatus = (item) => {
  if (!Immutable.Map.isMap(item)) {
    return '';
  }
  if (parseInt(item.get('cancelled', '')) === 1) {
    return 'cancelled';
  }
  if (item.get('schedule', '') !== '') {
    const scheduleTime = moment(item.get('schedule', ''));
    if (moment.isMoment(scheduleTime) && scheduleTime.isValid() && scheduleTime.isAfter(moment())) {
      return 'future';
    }
  }
  if (item.get('start_time', '') === '') {
    return 'idle';
  }
  if (item.get('active', false)
    || (parseInt(item.get('done', 0)) === 0 && item.get('start_time', '') !== '')
    || (parseInt(item.get('done', 0)) === 1 && item.getIn(['details', 'done'], 0) !== item.getIn(['details', 'total'], 0))
  ) {
    return 'active';
  }
  return 'done';
}

export const getServiceType = (service) => {
    if (!service || !Immutable.Map.isMap(service)) {
      return null;
    }
    if (service.get('quantitative', false)) {
      return 'quantitative';
    }
    if (service.get('balance_period', 'default') !== 'default') {
      return 'balance_period';
    }
    return 'normal';
  }

// BE-equivalent of `str_replace('_', '', ucwords($str, '_'))`: capitalise each
// '_'-segment's first letter, keep the rest, strip '_'. (Not `pascalCase` — that
// lower-cases first and breaks keys like `ABC`/`AB_data_files`.)
export const ucwordsStrip = (str = '') => String(str)
  .split('_')
  .map(word => (word ? word.charAt(0).toUpperCase() + word.slice(1) : word))
  .join('');

// `log.source` for a custom payment gateway, matching the BE: e.g.
// ('ABC','payments') => 'ABCPayments'; ('manual_files','payments') => 'ManualFilesPayments'.
export const buildPaymentFileSource = (paymentGateway, paymentsFileType) =>
  ucwordsStrip(paymentGateway) + ucwordsStrip(paymentsFileType);
