---
paths:
  - 'app/Models/**'
---

# Models

## Allow-list mass assignment
Declare the mass-assignable allow-list with the #[Fillable([...])] attribute on the model. Do not
use a $fillable property or $guarded.

## Query scopes: global via #[ScopedBy], local via #[Scope]
Register global scopes with the #[ScopedBy] attribute pointing to a dedicated class in
app/Models/Scopes. Write local scopes as protected methods with the #[Scope] attribute. Keep a
scopeXxx() method only where the scope's name is already taken by a relation, accessor, or other
method on the model.

## Observers via #[ObservedBy]
Register model observers with the #[ObservedBy(...)] attribute on the model. Do not call
Model::observe() in a provider.

## Attribute-class accessors and mutators
Define accessors and mutators as methods returning an Attribute instance, not legacy
getXxxAttribute()/setXxxAttribute() methods. Keep a legacy accessor only where the attribute's
name is already taken by another method on the model.

## Compose model behavior via concern traits
Extract reusable model behavior into App\Traits concern traits (Has*/CanBe*/Clears*) and compose
them onto models.

## Enums as string columns with PHP-enum casts
Store enums as string() columns and cast to an App\Models\Enums backed enum on the model. Do not use
DB enum() columns.

## Content models clear caches
Models exposed through the API or dashboard use the ClearsResponseCache and ClearsApiCache traits so
writes invalidate cached responses.

## Models shown in Filament implement HasLabel
Models displayed in Filament implement Filament\Support\Contracts\HasLabel via the HasResourceLabel
trait, and add HasResourceUrl when they link to a resource page.
