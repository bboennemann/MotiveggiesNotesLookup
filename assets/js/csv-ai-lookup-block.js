(function () {
  const { registerBlockType } = wp.blocks;
  const { __ } = wp.i18n;
  const { InspectorControls } = wp.blockEditor || wp.editor;
  const { PanelBody, SelectControl } = wp.components;

  const entries =
    (window.CSVAILookupBlockData && window.CSVAILookupBlockData.entries) || [];

  const entryOptions = [
    { label: __('Auto (match page)', 'csv-ai-lookup'), value: '' },
    ...entries.map((entry) => ({
      label: entry.label || entry.id,
      value: entry.id,
    })),
  ];

  registerBlockType('csv-ai-lookup/form', {
    title: __('CSV-AI Lookup', 'csv-ai-lookup'),
    icon: 'search',
    category: 'widgets',
    attributes: {
      entryId: { type: 'string', default: '' },
    },
    edit: (props) => {
      const { attributes, setAttributes } = props;
      return (
        wp.element.createElement(
          'div',
          { className: 'csv-ai-lookup-block' },
          wp.element.createElement(
            InspectorControls,
            null,
            wp.element.createElement(
              PanelBody,
              { title: __('Settings', 'csv-ai-lookup'), initialOpen: true },
              wp.element.createElement(SelectControl, {
                label: __('Entry', 'csv-ai-lookup'),
                value: attributes.entryId,
                options: entryOptions,
                onChange: (value) => setAttributes({ entryId: value }),
              })
            )
          ),
          wp.element.createElement(
            'p',
            null,
            __('CSV-AI Lookup form will render on the front end.', 'csv-ai-lookup')
          )
        )
      );
    },
    save: () => null,
  });
})();
