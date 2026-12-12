(function () {
  'use strict';
  const dictionary = window.MATRIXPOS_I18N || {};
  if (!dictionary || Object.keys(dictionary).length === 0) return;

  const skipTags = new Set(['SCRIPT', 'STYLE', 'CODE', 'PRE', 'TEXTAREA', 'OPTION']);
  const exactTranslate = (text) => {
    const trimmed = String(text || '').trim();
    if (!trimmed) return null;
    return Object.prototype.hasOwnProperty.call(dictionary, trimmed) ? dictionary[trimmed] : null;
  };

  function translateTextNode(node) {
    if (!node || !node.parentElement || skipTags.has(node.parentElement.tagName)) return;
    if (node.parentElement.closest('[data-no-translate], .no-translate')) return;
    const translated = exactTranslate(node.nodeValue);
    if (translated === null) return;
    const original = node.nodeValue;
    const leading = original.match(/^\s*/)?.[0] || '';
    const trailing = original.match(/\s*$/)?.[0] || '';
    node.nodeValue = leading + translated + trailing;
  }

  function translateAttributes(root) {
    const nodes = root.querySelectorAll ? root.querySelectorAll('[placeholder],[title],[aria-label],input[type="button"],input[type="submit"]') : [];
    nodes.forEach((el) => {
      ['placeholder', 'title', 'aria-label'].forEach((attr) => {
        if (!el.hasAttribute(attr)) return;
        const translated = exactTranslate(el.getAttribute(attr));
        if (translated !== null) el.setAttribute(attr, translated);
      });
      if ((el.type === 'button' || el.type === 'submit') && el.value) {
        const translated = exactTranslate(el.value);
        if (translated !== null) el.value = translated;
      }
    });
  }

  function translateRoot(root) {
    if (!root) return;
    if (root.nodeType === Node.TEXT_NODE) {
      translateTextNode(root);
      return;
    }
    if (root.nodeType !== Node.ELEMENT_NODE && root.nodeType !== Node.DOCUMENT_NODE && root.nodeType !== Node.DOCUMENT_FRAGMENT_NODE) return;
    if (root.nodeType === Node.ELEMENT_NODE && (skipTags.has(root.tagName) || root.matches('[data-no-translate], .no-translate'))) return;
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    const nodes = [];
    while (walker.nextNode()) nodes.push(walker.currentNode);
    nodes.forEach(translateTextNode);
    translateAttributes(root);
  }

  document.addEventListener('DOMContentLoaded', function () {
    translateRoot(document.body);
    const observer = new MutationObserver((mutations) => {
      mutations.forEach((mutation) => {
        mutation.addedNodes.forEach(translateRoot);
      });
    });
    observer.observe(document.body, { childList: true, subtree: true });
  });
})();
