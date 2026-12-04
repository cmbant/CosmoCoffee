// MathJax 3 configuration. Code blocks (<pre>, <code>) are skipped by default, so $VAR in [code] stays literal.
// Post authors are untrusted: the TeX html extension (\href, \style, \class, \cssId) is removed and can't be
// pulled back in with \require; ui/safe additionally filters any URLs/styles/classes/ids MathJax would emit.
window.MathJax = {
  loader: { load: ['ui/safe'] },
  safe: {
    allow: { URLs: 'safe', classes: 'safe', cssIDs: 'safe', styles: 'safe' },
    safeProtocols: { http: true, https: true, file: false, javascript: false, data: false }
  },
  tex: {
    packages: { '[-]': ['html'] },
    require: { allow: { html: false } },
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
