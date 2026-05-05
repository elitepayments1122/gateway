/**
 * PsiFi WooCommerce Blocks Integration
 *
 * Registers the PsiFi payment method with WooCommerce Blocks checkout.
 */

const { registerPaymentMethod } = window.wc.wcBlocksRegistry;
const { getSetting } = window.wc.wcSettings;
const { createElement } = window.wp.element;
const { decodeEntities } = window.wp.htmlEntities;

const settings = getSetting('psifi_data', {});

const defaultTitle = 'Secure Checkout';
const defaultDescription = 'Pay securely with your preferred payment method.';

const title = decodeEntities(settings.title) || defaultTitle;
const description = decodeEntities(settings.description) || defaultDescription;
const enableForMethods = Array.isArray(settings.enableForMethods) ? settings.enableForMethods : [];

const normalizeBooleanSetting = (value, defaultValue) => {
  if (typeof value === 'boolean') {
    return value;
  }

  if (typeof value === 'string') {
    const normalized = value.toLowerCase().trim();
    if (normalized === 'yes' || normalized === 'true' || normalized === '1') {
      return true;
    }
    if (normalized === 'no' || normalized === 'false' || normalized === '0' || normalized === '') {
      return false;
    }
  }

  if (typeof value === 'number') {
    if (value === 1) {
      return true;
    }
    if (value === 0) {
      return false;
    }
  }

  return defaultValue;
};

const enableForVirtual = normalizeBooleanSetting(settings.enableForVirtual, true);

/**
 * Content component shown when payment method is selected
 */
const Content = () => {
  return createElement('div', { className: 'psifi-payment-description' }, description);
};

/**
 * Label component shown in payment method list
 */
const Label = (props) => {
  const { PaymentMethodLabel } = props.components;
  return createElement(PaymentMethodLabel, { text: title });
};

const collectSelectedMethodIds = (value) => {
  if (!value) {
    return [];
  }

  if (typeof value === 'string') {
    return [value];
  }

  if (Array.isArray(value)) {
    return value.reduce(
      (accumulator, entry) => accumulator.concat(collectSelectedMethodIds(entry)),
      []
    );
  }

  if (typeof value === 'object') {
    if (typeof value.rate_id === 'string') {
      return [value.rate_id];
    }
    if (typeof value.id === 'string') {
      return [value.id];
    }

    return Object.values(value).reduce(
      (accumulator, entry) => accumulator.concat(collectSelectedMethodIds(entry)),
      []
    );
  }

  return [];
};

const isShippingMethodAllowed = (selectedShippingMethods) => {
  if (enableForMethods.length === 0) {
    return true;
  }

  const selectedMethodIds = collectSelectedMethodIds(selectedShippingMethods);
  if (selectedMethodIds.length === 0) {
    return false;
  }

  return selectedMethodIds.some((methodId) =>
    enableForMethods.some((allowed) => {
      if (methodId === allowed) {
        return true;
      }

      return allowed.indexOf(':') === -1 && methodId.indexOf(`${allowed}:`) === 0;
    })
  );
};

const canMakePayment = ({
  cartNeedsShipping = false,
  selectedShippingMethods = [],
}) => {
  if (!enableForVirtual && !cartNeedsShipping) {
    return false;
  }

  if (!cartNeedsShipping) {
    return true;
  }

  return isShippingMethodAllowed(selectedShippingMethods);
};

/**
 * PsiFi payment method configuration
 */
const psifiPaymentMethod = {
  name: 'psifi',
  label: createElement(Label, null),
  content: createElement(Content, null),
  edit: createElement(Content, null),
  canMakePayment,
  ariaLabel: title,
  supports: {
    features: settings.supports || ['products'],
  },
};

// Register the payment method
registerPaymentMethod(psifiPaymentMethod);
