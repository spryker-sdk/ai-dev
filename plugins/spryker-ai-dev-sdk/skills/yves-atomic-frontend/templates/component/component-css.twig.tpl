{% extends model('component') %}

{% define config = { name: '{{NAME}}' } %}  {# no TS class: the tag stays the default div #}
{% define data = { title: required } %}  {# new keys on existing components must be optional #}

{% block body %}
    <span class="{{ config.name }}__title">{{ data.title }}</span>
{% endblock %}
