/**
 * The Manual gateway’s checkout module. The order is placed now and paid for later.
 */
export default {
  async mount(element, {ui, t, startPayment}) {
    element.append(
      ui.note(
        t(
          'You won’t be charged now. We’ll send you the details for completing your payment after you place your order.'
        )
      )
    );

    return {
      submitLabel: t('Place order'),
      submit: () => startPayment(),
      destroy: () => element.replaceChildren(),
    };
  },
};
