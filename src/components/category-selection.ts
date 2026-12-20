import { Component, input, output } from '@angular/core';
import { CATEGORY_LABELS, type TalkCategory, type TalkKind } from '../api';

@Component({
  selector: 'section[appCategorySelection]',
  templateUrl: './category-selection.html',
})
export class CategorySelection {
  readonly categories = input.required<TalkCategory[]>();
  readonly selectCategory = output<TalkKind>();
  readonly labels = CATEGORY_LABELS;
}
