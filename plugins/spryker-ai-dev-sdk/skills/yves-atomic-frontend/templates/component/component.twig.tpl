{% extends model('component') %}

{% define config = { name: '{{NAME}}', tag: '{{NAME}}' } %}  {# tag == name with a TS class; default div #}
{% define data = { title: required, items: [] } %}  {# new keys on existing components must be optional #}
{% define attributes = { 'target-selector': '' } %}  {# root attrs; true = bare, false/null = omitted #}

{% block body %}
    <button type="button" class="{{ config.name }}__trigger {{ config.jsName }}__trigger" {{ qa('{{NAME}}-trigger') }}>
        {{ '{{GLOSSARY}}.trigger' | trans }}
    </button>
{% endblock %}
