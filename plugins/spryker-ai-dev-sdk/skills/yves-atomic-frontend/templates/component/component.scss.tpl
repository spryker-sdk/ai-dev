@mixin {{MIXIN}}($name: '.{{NAME}}') {
    #{$name} {
        padding: map.get($setting-spacing, 'default');

        @content;
    }
}

@include {{MIXIN}};
