// MathJax 3 configuration. Code blocks (<pre>, <code>) are skipped by default, so $VAR in [code] stays literal.
window.MathJax = {
  tex: {
    inlineMath: [['$', '$'], ['\\(', '\\)']],
    displayMath: [['$$', '$$'], ['\\[', '\\]']],
    processEscapes: true,
    macros: { alt: '\\lesssim', agt: '\\gtrsim', lsim: '\\lesssim', gsim: '\\gtrsim', simlt: '\\lesssim', simgt: '\\gtrsim', Msun: 'M_\\odot', msun: 'M_\\odot', sun: '\\odot', degr: '^\\circ', farcs: '.\\!\\!^{\\prime\\prime}' }
  },
  options: {
    skipHtmlTags: ['script', 'noscript', 'style', 'textarea', 'pre', 'code', 'annotation', 'annotation-xml'],
    processHtmlClass: 'math-ok',
    ignoreHtmlClass: 'site-header|site-footer|toolbar'
  },
  chtml: { scale: 0.95 }
};
