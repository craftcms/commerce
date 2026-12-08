/**
 * The Dummy gateway’s checkout module. It takes any card details, and fails for card numbers that end in an odd digit.
 */
export default {
  async mount(element, {ui, t, config, startPayment}) {
    const card = config.testCard ?? {};
    element.append(
      ui.note(t('Test payment gateway. No card will be charged.'), 'warning'),
      ui.grid([
        ui.field({
          name: 'firstName',
          label: t('First name'),
          value: card.firstName,
          autocomplete: 'cc-given-name',
        }),
        ui.field({
          name: 'lastName',
          label: t('Last name'),
          value: card.lastName,
          autocomplete: 'cc-family-name',
        }),
        ui.field({
          name: 'number',
          label: t('Card number'),
          value: card.number,
          inputmode: 'numeric',
          autocomplete: 'cc-number',
          span: 2,
        }),
        ui.field({
          name: 'expiry',
          label: t('MM / YYYY'),
          value: card.expiry,
          autocomplete: 'cc-exp',
        }),
        ui.field({
          name: 'cvv',
          label: t('CVC'),
          value: card.cvv,
          inputmode: 'numeric',
          autocomplete: 'cc-csc',
        }),
      ])
    );
    element.firstChild.classList.add('mb-3');

    return {
      submit: () => startPayment(ui.values(element)),
      destroy: () => element.replaceChildren(),
    };
  },
};
