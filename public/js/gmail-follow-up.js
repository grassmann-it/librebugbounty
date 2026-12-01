(() => {
  'use strict';

  document.querySelectorAll('.gmail-follow-up-form').forEach(form => {
    const reason = form.querySelector('select[name="reason"]');
    if (!reason) return;
    const feedback = form.querySelector('textarea[name="feedback"]');
    const error = form.querySelector('[data-feedback-required]');
    const updateValidity = () => {
      feedback.required = reason.value === 'text_bad';
      // Match the server's trimming of spaces, line breaks, and tabs.
      const missing = feedback.required && !/[^ \t\r\n\v]/.test(feedback.value);
      feedback.setCustomValidity(missing ? error.dataset.feedbackRequired : '');
    };
    const showError = () => {
      if (!feedback.validity.customError) return;
      error.textContent = error.dataset.feedbackRequired;
      error.hidden = false;
      feedback.setAttribute('aria-invalid', 'true');
    };
    const update = () => {
      updateValidity();
      if (feedback.validity.valid) {
        feedback.removeAttribute('aria-invalid');
        error.hidden = true;
        error.textContent = '';
      }
    };
    reason.addEventListener('change', update);
    feedback.addEventListener('input', update);
    feedback.addEventListener('invalid', showError);
    updateValidity();
  });
})();
